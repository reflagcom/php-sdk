<?php

declare(strict_types=1);

namespace Reflag\Tests\Integration;

use Illuminate\Support\Facades\Artisan;
use Orchestra\Testbench\TestCase;
use Reflag\ClientStatus;
use Reflag\Fallback\RedisFallbackProvider;
use Reflag\Internal\Definitions;
use Reflag\Laravel\Facades\Reflag;
use Reflag\Laravel\LaravelStore;
use Reflag\Laravel\ReflagServiceProvider;
use Reflag\ReflagClient;
use Reflag\Tests\FakeReflag;
use Reflag\Tests\Flags;

/**
 * Against a real Redis server, with phpredis when the extension is loaded and Predis otherwise
 * (REFLAG_TEST_REDIS_CLIENT overrides). Skipped unless REFLAG_TEST_REDIS_HOST is set.
 */
final class RedisTest extends TestCase
{
    private FakeReflag $reflag;

    protected function setUp(): void
    {
        if ((string) getenv('REFLAG_TEST_REDIS_HOST') === '') {
            $this->markTestSkipped('Set REFLAG_TEST_REDIS_HOST to run Redis integration tests');
        }

        parent::setUp();
        $this->app['redis']->connection()->flushdb();
        $this->app['redis']->connection('cache')->flushdb();
    }

    private static function connection(int $database): array
    {
        return ['host' => getenv('REFLAG_TEST_REDIS_HOST'), 'port' => (int) (getenv('REFLAG_TEST_REDIS_PORT') ?: 6379), 'database' => $database];
    }

    private static function client(): string
    {
        return getenv('REFLAG_TEST_REDIS_CLIENT') ?: (extension_loaded('redis') ? 'phpredis' : 'predis');
    }

    protected function getPackageProviders($app): array
    {
        return [ReflagServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        Definitions::clearMemo();
        $this->reflag = new FakeReflag();
        $app->instance('reflag.http_client', $this->reflag->client);
        $app['config']->set('database.redis', [
            'client' => self::client(),
            'options' => ['prefix' => 'reflag-test:'],
            'default' => self::connection(0),
            // As in Laravel's default config, the cache lives in its own database.
            'cache' => self::connection(1),
        ]);
        $app['config']->set('cache.default', 'redis');
        $app['config']->set('cache.stores.redis', ['driver' => 'redis', 'connection' => 'cache', 'lock_connection' => 'default']);
        $app['config']->set('reflag.secret_key', 'sec_redis');
    }

    private function newRequest(): void
    {
        $this->app->forgetInstance(ReflagClient::class);
        Reflag::clearResolvedInstances();
        Definitions::clearMemo();
    }

    public function testFallbackProviderRoundTripsSnapshots(): void
    {
        $provider = new RedisFallbackProvider($this->app['redis']->connection());
        [$a, $b] = [hash('sha256', 'environment-a'), hash('sha256', 'environment-b')];
        $this->assertNull($provider->load($a));

        $snapshot = ['schemaVersion' => 2, 'flagStateVersion' => 3, 'flags' => [['key' => 'x', 'variants' => new \stdClass()]], 'segments' => []];
        $provider->save($a, $snapshot);

        $loaded = $provider->load($a);
        $this->assertSame(3, $loaded['flagStateVersion']);
        $this->assertInstanceOf(\stdClass::class, $loaded['flags'][0]->variants, 'empty objects survive');
        $this->assertNull($provider->load($b));
        $this->assertMatchesRegularExpression('/^reflag:flags-fallback:v2:[0-9a-f]{16}$/', $provider->key($a));
    }

    public function testRedisFallbackKeepsNewerSnapshotsWithLaravelAndStandaloneClients(): void
    {
        $connection = $this->app['redis']->connection();
        $laravel = new RedisFallbackProvider($connection);
        $standalone = new RedisFallbackProvider($connection->client());
        $namespace = hash('sha256', 'redis-fallback-order');
        $snapshot = ['schemaVersion' => 2, 'savedAt' => '2026-03-01T00:00:00Z', 'flags' => [], 'segments' => []];
        $newer = [...$snapshot, 'flagStateVersion' => 10];
        $later = [...$snapshot, 'savedAt' => '2026-03-02T00:00:00Z'];

        $connection->set($laravel->key($namespace), '{corrupt');
        $laravel->save($namespace, $newer);
        $standalone->save($namespace, [...$later, 'flagStateVersion' => 9]);
        $laravel->save($namespace, $later);
        $this->assertSame($newer, $standalone->load($namespace));

        $refreshed = [...$later, 'flagStateVersion' => 10];
        $standalone->save($namespace, $refreshed);
        $this->assertSame($refreshed, $laravel->load($namespace));
        $next = [...$later, 'flagStateVersion' => 11];
        $laravel->save($namespace, $next);
        $this->assertSame($next, $standalone->load($namespace));
    }

    public function testRedisCacheIsAnAtomicSharedStore(): void
    {
        $store = new LaravelStore(cache()->store('redis'));
        $this->assertTrue($store->isShared());
        $this->assertTrue($store->supportsAtomicOperations());
        $this->assertTrue($store->add('k', 'first', 10));
        $this->assertFalse($store->add('k', 'second', 10));
        $this->assertSame('first', $store->get('k'));
        $this->assertSame(1, $store->increment('n'));
        $this->assertSame(2, $store->increment('n'));
        $release = $store->lock('l', 10);
        $this->assertNotNull($release);
        $this->assertNull($store->lock('l', 10));
        $release();
        $this->assertNotNull($store->lock('l', 10));
    }

    public function testTelemetryIsBufferedInRedisAcrossRequests(): void
    {
        $this->reflag->flags([Flags::boolean('dash')]);
        Reflag::updateUser('u1', ['step' => 'first']);
        $this->app->terminate();
        $this->assertCount(1, $this->reflag->requests('/bulk'), 'first request drains (no previous drain)');

        $this->newRequest();
        Reflag::updateUser('u1', ['step' => 'second']);
        $this->assertTrue(Reflag::getFlag('dash'));
        $this->app->terminate();
        $this->assertCount(1, $this->reflag->requests('/bulk'), 'buffered within the flush interval');
        $this->assertCount(1, $this->reflag->requests('/flags'), 'definitions came from Redis');

        Artisan::call('reflag:flush');
        $this->assertStringContainsString('Sent 2 Reflag telemetry events', Artisan::output());
        $this->assertContains(['step' => 'second'], array_column($this->reflag->events(), 'attributes'));
    }

    public function testRedisFallbackDriverServesColdStartsDuringOutages(): void
    {
        config(['reflag.fallback.driver' => 'redis', 'reflag.fallback.connection' => 'default']);
        $this->reflag->flags([Flags::boolean('dash')], 9);
        $this->assertTrue(Reflag::getFlag('dash'));
        $this->assertSame(ClientStatus::Ready, Reflag::status());

        // Fresh deployment: empty cache and Reflag unreachable.
        cache()->store('redis')->flush();
        $this->newRequest();
        $this->reflag->networkError()->networkError()->networkError();
        $this->assertTrue(Reflag::getFlag('dash'), 'served from the Redis fallback snapshot');
        $this->assertSame(ClientStatus::Fallback, Reflag::status());
        $this->assertSame(9, Reflag::flagStateVersion());
    }
}
