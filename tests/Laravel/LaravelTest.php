<?php

declare(strict_types=1);

namespace Reflag\Tests\Laravel;

use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\TestCase;
use Reflag\ClientStatus;
use Reflag\Contracts\ProvidesReflagContext;
use Reflag\Internal\Definitions;
use Reflag\Laravel\Facades\Reflag;
use Reflag\Laravel\LaravelStore;
use Reflag\Laravel\ReflagServiceProvider;
use Reflag\ReflagClient;
use Reflag\ReflagContext;
use Reflag\Tests\FakeReflag;
use Reflag\Tests\Flags;

final class LaravelTest extends TestCase
{
    private FakeReflag $reflag;

    protected function getPackageProviders($app): array
    {
        return [ReflagServiceProvider::class];
    }

    protected function getPackageAliases($app): array
    {
        return ['Reflag' => Reflag::class];
    }

    protected function defineEnvironment($app): void
    {
        Definitions::clearMemo();
        $this->reflag = new FakeReflag();
        $app->instance('reflag.http_client', $this->reflag->client);
        $app['config']->set('reflag.secret_key', 'sec_laravel');
        $app['config']->set('cache.default', 'array');
        $app['config']->set('database.default', 'testing');
    }

    private function useDatabaseCache(): void
    {
        Schema::create('cache', function ($table) {
            $table->string('key')->primary();
            $table->mediumText('value');
            $table->integer('expiration');
        });
        Schema::create('cache_locks', function ($table) {
            $table->string('key')->primary();
            $table->string('owner');
            $table->integer('expiration');
        });
        config(['cache.stores.database' => ['driver' => 'database', 'table' => 'cache', 'lock_table' => 'cache_locks', 'connection' => null], 'reflag.cache_store' => 'database']);
        $this->app->forgetInstance(ReflagClient::class);
        Reflag::clearResolvedInstances();
    }

    public function testFacadeEvaluatesAgainstTheSignedInUser(): void
    {
        $this->reflag->flags([Flags::boolean('dash', ['acme'])]);
        config(['reflag.context.company' => fn ($user) => ['id' => $user->team_id]]);
        $this->app->forgetInstance(\Reflag\Contracts\ContextResolver::class);
        $this->app->forgetInstance(ReflagClient::class);

        $this->assertFalse(Reflag::getFlag('dash'), 'guests have no company');
        $this->actingAs(new GenericUser(['id' => 7, 'name' => 'Ada', 'email' => 'ada@example.com', 'team_id' => 'acme', 'remember_token' => null]));
        $this->assertTrue(Reflag::getFlag('dash'));
        $this->assertTrue(Reflag::for(['company' => ['id' => 'acme']])->getFlag('dash'));

        $this->app->terminate();
        $events = $this->reflag->events();
        $this->assertContains(['type' => 'user', 'userId' => '7', 'attributes' => ['name' => 'Ada', 'email' => 'ada@example.com']], $events);
    }

    public function testModelsCanProvideTheirOwnContext(): void
    {
        $this->reflag->flags([Flags::boolean('dash', ['team-9'])]);
        $user = new class implements ProvidesReflagContext {
            public function toReflagContext(): array
            {
                return ['user' => ['id' => 'u1', 'plan' => 'pro'], 'company' => ['id' => 'team-9']];
            }
        };

        $this->assertTrue(Reflag::getFlag('dash', false, $user));
        $this->assertTrue(Reflag::for($user)->getFlag('dash'));
    }

    public function testConfigOverridesAndEnvironmentLists(): void
    {
        config(['reflag.offline' => true, 'reflag.overrides' => ['theme' => 'dark'], 'reflag.flags_enabled' => 'a,b', 'reflag.flags_disabled' => 'c']);
        $this->app->forgetInstance(ReflagClient::class);

        $this->assertSame('dark', Reflag::getFlag('theme', 'light'));
        $this->assertTrue(Reflag::getFlag('a'));
        $this->assertFalse(Reflag::getFlag('c'));
        $this->assertSame(ClientStatus::Offline, Reflag::status());
    }

    public function testBladeDirectives(): void
    {
        $this->reflag->flags([Flags::boolean('on', null, false), Flags::boolean('off', ['nobody'])], 4);

        $html = Blade::render("@flag('on') yes @else no @endflag|@flag('off') yes @elseflag('on') second @endflag|@unlessflag('off') hidden @endflag");
        $this->assertSame('yes | second | hidden', trim($html));

        $script = Blade::render('@reflagBootstrap(["user" => ["id" => "u1", "name" => "</script>"]])');
        $this->assertStringNotContainsString('</script>', $script);
        $payload = json_decode($script, true);
        $this->assertSame(2, $payload['protocolVersion']);
        $this->assertSame(4, $payload['flagStateVersion']);
        $this->assertSame(['on'], array_keys($payload['flags']));
        $this->assertSame('</script>', $payload['context']['user']['name']);
    }

    public function testFakeRecordsChecksAndTracking(): void
    {
        $fake = Reflag::fake(['dash' => true, 'model' => ['name' => 'big']]);

        $this->assertTrue(Reflag::getFlag('dash', false, ['user' => ['id' => 'u1']]));
        $this->assertSame(['name' => 'big'], Reflag::getFlag('model', null));
        Reflag::track('u1', 'opened', ['surface' => 'nav']);
        Reflag::updateUser('u1');

        $fake->assertFlagChecked('dash', fn ($event) => $event['evalContext']['user']['id'] === 'u1');
        $fake->assertFlagChecked('model');
        $fake->assertFlagNotChecked('other');
        $fake->assertTracked('opened', ['surface' => 'nav']);
        $fake->assertNotTracked('closed');
        $fake->assertUserUpdated('u1');
        $this->assertSame([], $this->reflag->requests(), 'the fake makes no requests');
        $this->assertSame($fake, app(ReflagClient::class));
    }

    public function testFakeUsesTheSignedInUser(): void
    {
        $fake = Reflag::fake(fn (ReflagContext $context) => ['beta' => $context->userId() === '5']);
        $this->assertFalse(Reflag::getFlag('beta'));
        $this->actingAs(new GenericUser(['id' => 5, 'remember_token' => null]));
        $this->assertTrue(Reflag::getFlag('beta'));
        $fake->assertNothingTracked();
    }

    public function testArrayCacheFallsBackToRequestTelemetry(): void
    {
        $this->reflag->flags([]);
        $store = new LaravelStore(cache()->store('array'));
        $this->assertFalse($store->isShared());

        Reflag::track('u1', 'opened');
        $this->app->terminate();
        $this->assertCount(1, $this->reflag->requests('/bulk'));
    }

    public function testDatabaseCacheBuffersTelemetryAcrossRequests(): void
    {
        $this->useDatabaseCache();
        $store = new LaravelStore(cache()->store('database'));
        $this->assertTrue($store->isShared());
        $this->assertTrue($store->supportsAtomicOperations());
        $this->assertSame(1, $store->increment('counter'));
        $this->assertSame(2, $store->increment('counter'));
        $release = $store->lock('l', 10);
        $this->assertNotNull($release);
        $this->assertNull($store->lock('l', 10));
        $release();
        $this->assertNotNull($store->lock('l', 10));

        $this->reflag->flags([Flags::boolean('dash')]);
        Reflag::track('u1', 'first');
        $this->app->terminate();
        $this->assertCount(1, $this->reflag->requests('/bulk'), 'first request drains (no previous drain)');

        // A second "request" within the flush interval only buffers.
        $this->app->forgetInstance(ReflagClient::class);
        Reflag::clearResolvedInstances();
        Definitions::clearMemo();
        Reflag::track('u1', 'second');
        $this->assertTrue(Reflag::getFlag('dash'));
        $this->app->terminate();
        $this->assertCount(1, $this->reflag->requests('/bulk'));
        $this->assertCount(1, $this->reflag->requests('/flags'), 'definitions came from the database cache');

        Artisan::call('reflag:flush');
        $this->assertStringContainsString('Sent 2 Reflag telemetry events', Artisan::output());
        $this->assertContains('second', array_column($this->reflag->events(), 'event'));
        $this->assertContains('dash', array_column($this->reflag->events(), 'key'));
    }

    public function testRefreshCommand(): void
    {
        $this->reflag->flags([Flags::boolean('dash')], 12);
        $this->assertSame(0, Artisan::call('reflag:refresh'));
        $this->assertStringContainsString('version 12', Artisan::output());

        $this->reflag->respond(401);
        $this->assertSame(1, Artisan::call('reflag:refresh'));

        $this->assertSame(2, Artisan::call('reflag:refresh', ['--wait-for-version' => 'abc']));
    }

    public function testQueueJobsFlushTelemetry(): void
    {
        $this->reflag->flags([]);
        Reflag::track('u1', 'from-job');
        event(new \Illuminate\Queue\Events\JobProcessed('sync', new \Illuminate\Queue\Jobs\SyncJob($this->app, '{}', 'sync', 'default')));
        $this->assertSame('from-job', $this->reflag->events()[0]['event']);
    }

    public function testConfigIsPublishable(): void
    {
        $this->assertArrayHasKey(ReflagServiceProvider::class, \Illuminate\Support\ServiceProvider::$publishes);
        $this->assertSame('sec_laravel', config('reflag.secret_key'));
    }
}
