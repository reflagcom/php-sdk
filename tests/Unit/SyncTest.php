<?php

declare(strict_types=1);

namespace Reflag\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Reflag\ClientStatus;
use Reflag\Contracts\FlagsFallbackProvider;
use Reflag\Fallback\FileFallbackProvider;
use Reflag\Fallback\ReflagFallbackProviders;
use Reflag\Internal\Definitions;
use Reflag\Internal\Json;
use Reflag\ReflagClient;
use Reflag\ReflagOptions;
use Reflag\Store\InMemoryStore;
use Reflag\TelemetryDriver;
use Reflag\Tests\FakeReflag;
use Reflag\Tests\Flags;
use Reflag\Tests\FrozenClock;
use Reflag\Tests\MemoryLogger;

/** A store that reports itself as shared, standing in for Redis/memcached/database caches. */
class SharedMemoryStore implements \Reflag\Contracts\SharedStore
{
    public function __construct(public InMemoryStore $inner)
    {
    }

    public function isShared(): bool
    {
        return true;
    }

    public function supportsAtomicOperations(): bool
    {
        return true;
    }

    public function get(string $key): mixed
    {
        return $this->inner->get($key);
    }

    public function put(string $key, mixed $value, ?int $ttl = null): void
    {
        $this->inner->put($key, $value, $ttl);
    }

    public function add(string $key, mixed $value, int $ttl): bool
    {
        return $this->inner->add($key, $value, $ttl);
    }

    public function increment(string $key): int
    {
        return $this->inner->increment($key);
    }

    public function delete(string $key): void
    {
        $this->inner->delete($key);
    }

    public function lock(string $name, int $seconds): ?\Closure
    {
        return $this->inner->lock($name, $seconds);
    }
}

final class SyncTest extends TestCase
{
    private FakeReflag $reflag;

    private FrozenClock $clock;

    private SharedMemoryStore $store;

    private MemoryLogger $logger;

    protected function setUp(): void
    {
        Definitions::clearMemo();
        $this->reflag = new FakeReflag();
        $this->clock = new FrozenClock();
        $this->store = new SharedMemoryStore(new InMemoryStore($this->clock));
        $this->logger = new MemoryLogger();
    }

    /** A new client as a new request would create it: empty process memo, same shared store. */
    private function request(array $options = []): ReflagClient
    {
        Definitions::clearMemo();

        return new ReflagClient(new ReflagOptions(...$options + [
            'secretKey' => 'sec_test',
            'httpClient' => $this->reflag->client,
            'clock' => $this->clock,
            'store' => $this->store,
            'logger' => $this->logger,
            'telemetryDriver' => TelemetryDriver::Request,
            'fetchRetries' => 0,
        ]));
    }

    public function testConditionalRevalidationAfterRefreshInterval(): void
    {
        $this->reflag->flags([Flags::boolean('dash')], 1, '"abc"');
        $client = $this->request();
        $this->assertTrue($client->getFlag('dash', false, ['other' => ['x' => 1]]));
        $client->terminate();
        $this->assertCount(1, $this->reflag->requests('/flags'), 'fresh snapshots are not refetched');

        $this->clock->advance(61);
        $client = $this->request(['telemetryDriver' => TelemetryDriver::Cache]);
        $this->reflag->respond(304);
        $this->assertTrue($client->getFlag('dash'), 'stale snapshots are served immediately');
        $this->assertCount(1, $this->reflag->requests('/flags'));
        $client->terminate();

        $requests = $this->reflag->requests('/flags');
        $this->assertCount(2, $requests);
        $this->assertSame('"abc"', $requests[1]->getHeaderLine('If-None-Match'));

        // Revalidated: fresh again, no further request.
        $client = $this->request();
        $client->getFlag('dash');
        $client->terminate();
        $this->assertCount(2, $this->reflag->requests('/flags'));
    }

    public function testChangedResponseReplacesSnapshotAndValidator(): void
    {
        $this->reflag->flags([Flags::boolean('dash')], 1, 'W/"one"');
        $this->request()->getFlag('dash');
        $this->clock->advance(61);

        $this->reflag->flags([Flags::boolean('dash', ['nobody'])], 2, 'W/"two"');
        $client = $this->request();
        $client->getFlag('dash');
        $client->terminate();

        $client = $this->request();
        $this->assertFalse($client->getFlag('dash'));
        $this->assertSame(2, $client->flagStateVersion());

        $this->clock->advance(61);
        $this->reflag->respond(304);
        $client->terminate();
        $this->assertSame('W/"two"', $this->reflag->requests('/flags')[2]->getHeaderLine('If-None-Match'));
    }

    public function testResponseWithoutEtagMakesNextRefreshUnconditional(): void
    {
        $this->reflag->flags([Flags::boolean('dash')], 1, '"abc"');
        $this->request()->getFlag('dash');
        $this->clock->advance(61);
        $this->reflag->flags([Flags::boolean('dash')], 2);
        $this->request()->refreshFlags();
        $this->clock->advance(61);
        $this->reflag->flags([Flags::boolean('dash')], 3);
        $this->request()->refreshFlags();

        $this->assertSame('', $this->reflag->requests('/flags')[2]->getHeaderLine('If-None-Match'));
    }

    public function testWaitForVersionIsUnconditional(): void
    {
        $this->reflag->flags([Flags::boolean('dash')], 1, '"abc"');
        $client = $this->request();
        $client->getFlag('dash');
        $this->reflag->flags([Flags::boolean('dash')], 5, '"def"');
        $this->assertTrue($client->refreshFlags(5));

        $request = $this->reflag->requests('/flags')[1];
        $this->assertSame('waitForVersion=5', $request->getUri()->getQuery());
        $this->assertSame('', $request->getHeaderLine('If-None-Match'));
        $this->assertTrue($client->refreshFlags(4), 'already at or past the target');
        $this->assertCount(2, $this->reflag->requests('/flags'));
    }

    public function testUnexpectedUnconditional304RecoversOnce(): void
    {
        $this->reflag->respond(304)->flags([Flags::boolean('dash')]);
        $this->assertTrue($this->request()->getFlag('dash'));
        $this->assertCount(2, $this->reflag->requests('/flags'));
        $this->assertSame('', $this->reflag->requests('/flags')[1]->getHeaderLine('If-None-Match'));
    }

    public function testRepeatedUnconditional304DoesNotLoopOrPublishEmpty(): void
    {
        $this->reflag->respond(304)->respond(304)->respond(304);
        $client = $this->request();
        $this->assertFalse($client->getFlag('dash'));
        $this->assertSame(ClientStatus::Degraded, $client->status());
        $this->assertCount(2, $this->reflag->requests('/flags'));
    }

    public function testOlderVersionNeverReplacesNewer(): void
    {
        $this->reflag->flags([Flags::boolean('dash')], 10);
        $this->request()->getFlag('dash');
        $this->reflag->flags([Flags::boolean('dash', ['nobody'])], 9);
        $client = $this->request();
        $client->refreshFlags();

        $this->assertTrue($this->request()->getFlag('dash'));
        $this->assertSame(10, $client->flagStateVersion());
    }

    public function testFailedRefreshKeepsSnapshotAndBacksOff(): void
    {
        $this->reflag->flags([Flags::boolean('dash')], 1, '"abc"');
        $this->request()->getFlag('dash');
        $this->clock->advance(61);

        $this->reflag->respond(503);
        $client = $this->request();
        $this->assertTrue($client->getFlag('dash'));
        $client->terminate();
        $this->assertCount(2, $this->reflag->requests('/flags'));

        // Within the backoff window: no new attempt.
        $this->clock->advance(1);
        $client = $this->request();
        $client->getFlag('dash');
        $client->terminate();
        $this->assertCount(2, $this->reflag->requests('/flags'));

        $this->clock->advance(2);
        $this->reflag->respond(304);
        $client = $this->request();
        $client->getFlag('dash');
        $client->terminate();
        $this->assertCount(3, $this->reflag->requests('/flags'));
        $this->assertSame('"abc"', $this->reflag->requests('/flags')[2]->getHeaderLine('If-None-Match'), 'a failure keeps the validator');
    }

    public function testRetriesTransientFailuresForExplicitRefresh(): void
    {
        $this->reflag->respond(500)->respond(429, '', ['Retry-After' => '0'])->flags([Flags::boolean('dash')]);
        $client = $this->request(['fetchRetries' => 3]);
        $this->assertTrue($client->refreshFlags());
        $this->assertCount(3, $this->reflag->requests('/flags'));
    }

    public function testAuthenticationFailureIsNotRetried(): void
    {
        $this->reflag->respond(401);
        $client = $this->request(['fetchRetries' => 3]);
        $this->assertFalse($client->refreshFlags());
        $this->assertCount(1, $this->reflag->requests('/flags'));
    }

    public function testColdStartOutageWithoutFallbackDoesNotStampede(): void
    {
        $this->reflag->respond(503);
        $this->assertFalse($this->request()->getFlag('dash'));
        $this->assertFalse($this->request()->getFlag('dash'));
        $this->assertCount(1, $this->reflag->requests('/flags'), 'later requests do not fetch synchronously');

        // The background refresh recovers once Reflag is back.
        $this->clock->advance(3);
        $this->reflag->flags([Flags::boolean('dash')]);
        $client = $this->request();
        $client->getFlag('dash');
        $client->terminate();
        $this->assertTrue($this->request()->getFlag('dash'));
    }

    public function testStaticFallbackOnColdStartOutage(): void
    {
        $this->reflag->respond(503);
        $client = $this->request(['fallbackProvider' => ReflagFallbackProviders::static(['dash' => true, 'model' => ['name' => 'small']])]);

        $this->assertTrue($client->getFlag('dash'));
        $this->assertSame(['name' => 'small'], $client->getFlag('model', null));
        $this->assertSame(ClientStatus::Fallback, $client->status());

        $this->reflag->accepted();
        $client->getFlag('dash', false, ['user' => ['id' => 'u']]);
        $client->flush();
        foreach ($this->reflag->events() as $event) {
            $this->assertArrayNotHasKey('evalResult', $event, 'static values have no authored identity');
        }
    }

    public function testFileFallbackRoundTripAndEtagAfterSave(): void
    {
        $directory = sys_get_temp_dir() . '/reflag-test-' . bin2hex(random_bytes(4));
        $provider = ReflagFallbackProviders::file($directory);
        $this->reflag->flags([Flags::boolean('dash'), Flags::value('obj', new \stdClass())], 4, '"abc"');
        $this->request(['fallbackProvider' => $provider])->getFlag('dash');

        $files = glob($directory . '/flags-fallback-v2-*.json');
        $this->assertCount(1, $files);
        $this->assertSame(0600, fileperms($files[0]) & 0777);
        $saved = json_decode(file_get_contents($files[0]), true);
        $this->assertSame(2, $saved['schemaVersion']);
        $this->assertSame(4, $saved['flagStateVersion']);
        $this->assertStringContainsString('"only":{}', file_get_contents($files[0]));
        $this->assertStringNotContainsString('sec_test', file_get_contents($files[0]));

        // A new deployment with an empty cache during an outage starts from the file.
        $this->store = new SharedMemoryStore(new InMemoryStore($this->clock));
        $this->reflag->respond(503);
        $client = $this->request(['fallbackProvider' => $provider]);
        $this->assertTrue($client->getFlag('dash'));
        $this->assertSame([], $client->getFlag('obj', null));
        $this->assertSame(ClientStatus::Fallback, $client->status());

        // The next refresh is unconditional: fallbacks carry no validator.
        $this->clock->advance(5);
        $this->reflag->flags([Flags::boolean('dash')], 5);
        $client->terminate();
        $this->assertSame('', $this->reflag->requests('/flags')[2]->getHeaderLine('If-None-Match'));
        $client = $this->request(['fallbackProvider' => $provider]);
        $client->getFlag('dash');
        $this->assertSame(ClientStatus::Ready, $client->status());

        array_map('unlink', glob($directory . '/*'));
        rmdir($directory);
    }

    public function testFailedFallbackSaveWithholdsValidator(): void
    {
        $provider = new class implements FlagsFallbackProvider {
            public function load(string $namespace): ?array
            {
                return null;
            }

            public function save(string $namespace, array $snapshot): void
            {
                throw new \RuntimeException('disk full');
            }
        };
        $this->reflag->flags([Flags::boolean('dash')], 1, '"abc"');
        $this->request(['fallbackProvider' => $provider])->getFlag('dash');
        $this->clock->advance(61);
        $this->reflag->flags([Flags::boolean('dash')], 1, '"abc"');
        $client = $this->request(['fallbackProvider' => $provider]);
        $client->getFlag('dash');
        $client->terminate();

        $this->assertSame('', $this->reflag->requests('/flags')[1]->getHeaderLine('If-None-Match'));
    }

    public function testCorruptFallbackIsIgnored(): void
    {
        $provider = new class implements FlagsFallbackProvider {
            public function load(string $namespace): ?array
            {
                return ['schemaVersion' => 1, 'flags' => []];
            }

            public function save(string $namespace, array $snapshot): void
            {
            }
        };
        $this->reflag->respond(503);
        $client = $this->request(['fallbackProvider' => $provider]);
        $this->assertFalse($client->getFlag('dash'));
        $this->assertSame(ClientStatus::Degraded, $client->status());
    }

    public function testCacheDriverBuffersAcrossRequestsAndDrainsInBatches(): void
    {
        $this->reflag->flags([Flags::boolean('dash')]);
        for ($i = 0; $i < 3; $i++) {
            $client = $this->request(['telemetryDriver' => TelemetryDriver::Cache, 'batchSize' => 2]);
            $client->updateUser('u' . $i);
            $client->terminate();
            if ($i === 0) {
                // The first request drained opportunistically (no previous drain).
                $this->reflag->accepted(5);
            }
        }

        $this->assertCount(1, $this->reflag->requests('/bulk'), 'later requests only buffer within the flush interval');
        $client = $this->request(['telemetryDriver' => TelemetryDriver::Cache, 'batchSize' => 2]);
        $this->assertSame(2, $client->drainTelemetry());
        $this->assertCount(2, $this->reflag->requests('/bulk'));
        $this->assertSame(['u1', 'u2'], array_column(array_slice($this->reflag->events(), 1), 'userId'));
        $this->assertSame(0, $client->drainTelemetry(), 'nothing left');
    }

    public function testCacheDriverKeepsBatchesWhenDeliveryFails(): void
    {
        $this->reflag->flags([]);
        $client = $this->request(['telemetryDriver' => TelemetryDriver::Cache]);
        $client->updateUser('u1');
        $this->reflag->bulk(503);
        $client->terminate();
        $this->assertCount(1, $this->reflag->requests('/bulk'), 'the opportunistic drain failed');

        $this->assertSame(1, $this->request(['telemetryDriver' => TelemetryDriver::Cache])->drainTelemetry());
        $this->assertCount(2, $this->reflag->requests('/bulk'));
        $this->assertSame('u1', $this->reflag->events()[1]['userId'], 'the failed batch was retried');
    }

    public function testCacheDriverWaitsForReservedSlotsThenSkipsLostOnes(): void
    {
        $this->reflag->flags([]);
        $client = $this->request(['telemetryDriver' => TelemetryDriver::Cache]);
        $prefix = 'reflag:' . substr(Json::canonicalHash(['secret' => 'sec_test', 'endpoint' => 'https://front.reflag.com/', 'protocol' => 2]), 0, 16) . ':';
        // Simulate a writer that reserved slot 1 but never stored it, followed by slot 2.
        $this->store->increment($prefix . 'events:seq');
        $this->store->put($prefix . 'events:slot:2', [['type' => 'user', 'userId' => 'late']]);
        $this->store->put($prefix . 'events:seq', 2);

        $this->assertSame(0, $client->drainTelemetry(), 'waits for the reserved slot');
        $this->clock->advance(31);
        $this->reflag->accepted();
        $this->assertSame(1, $client->drainTelemetry(), 'skips a slot missing past the grace period');
    }

    public function testCrossRequestDedupeThroughSharedStore(): void
    {
        $this->reflag->flags([Flags::boolean('dash')])->accepted(3);
        foreach ([1, 2] as $_) {
            $client = $this->request();
            $client->getFlag('dash', false, ['user' => ['id' => 'u']]);
            $client->terminate();
        }

        $this->assertCount(1, $this->reflag->requests('/bulk'));
        $this->clock->advance(61);
        $client = $this->request();
        $this->reflag->respond(304);
        $client->getFlag('dash', false, ['user' => ['id' => 'u']]);
        $client->terminate();
        $this->assertCount(2, $this->reflag->requests('/bulk'), 'sent again after the dedupe window');
    }

    public function testDestructorFlushes(): void
    {
        $this->reflag->flags([])->accepted();
        $client = $this->request();
        $client->updateUser('u1');
        unset($client);

        $this->assertCount(1, $this->reflag->requests('/bulk'));
    }

    public function testOfflineMakesNoRequests(): void
    {
        $client = $this->request(['offline' => true, 'fallbackProvider' => ReflagFallbackProviders::static(['dash' => true])]);
        $this->assertFalse($client->getFlag('dash'), 'offline mode does not load fallbacks');
        $client->updateUser('u');
        $client->terminate();
        $this->assertSame([], $this->reflag->requests());
    }

    public function testFileProviderRejectsBadNamespaces(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new FileFallbackProvider(sys_get_temp_dir()))->load('../etc/passwd');
    }

    private function prefix(): string
    {
        return 'reflag:' . substr(Json::canonicalHash(['secret' => 'sec_test', 'endpoint' => 'https://front.reflag.com/', 'protocol' => 2]), 0, 16) . ':';
    }

    public function testNumericFlagKeysWork(): void
    {
        $this->reflag->flags([Flags::boolean('123', secret: false), Flags::boolean('dash')]);
        $client = $this->request();
        $client->setFlagOverrides(['456' => true]);

        $this->assertTrue($client->getFlag('123'));
        $this->assertTrue($client->getFlag('456'));
        $this->assertSame(['123' => true, 'dash' => true, '456' => true], $client->getFlags());
        $this->assertArrayHasKey('123', $client->getFlagsForBootstrap()->flags);
    }

    public function testUnavailableStoreServesDefaults(): void
    {
        $store = new class (new InMemoryStore($this->clock)) extends SharedMemoryStore {
            public function get(string $key): mixed
            {
                throw new \RuntimeException('connection refused');
            }
        };
        $client = $this->request(['store' => $store, 'flagOverrides' => ['forced' => true]]);

        $this->assertFalse($client->getFlag('dash'));
        $this->assertSame('fallback', $client->getFlag('dash', 'fallback'));
        $this->assertTrue($client->getFlag('forced'), 'overrides still apply');
        $this->assertSame(ClientStatus::Degraded, $client->status());
        $this->assertContains('Reflag could not read flag definitions from the shared store: {error}', $this->logger->messages());
        $client->terminate();
    }

    public function testConcurrentRefreshDoesNotLookLikeAnEvictedSnapshot(): void
    {
        $this->reflag->flags([Flags::boolean('dash', ['nobody'])], 1)->flags([Flags::boolean('dash')], 2);
        $this->request()->getFlag('dash');

        // Another process publishes v2 (deleting the v1 snapshot) between this request's meta
        // read and its snapshot read.
        $other = $this->request();
        $inner = $this->store->inner;
        $racing = new class ($inner, fn () => $other->refreshFlags()) extends SharedMemoryStore {
            private bool $raced = false;

            public function __construct(InMemoryStore $inner, private readonly \Closure $race)
            {
                parent::__construct($inner);
            }

            public function get(string $key): mixed
            {
                if (!$this->raced && str_contains($key, ':snapshot:')) {
                    $this->raced = true;
                    ($this->race)();
                }

                return parent::get($key);
            }
        };
        Definitions::clearMemo();
        $client = new ReflagClient(new ReflagOptions(secretKey: 'sec_test', httpClient: $this->reflag->client, clock: $this->clock, store: $racing, logger: $this->logger, telemetryDriver: TelemetryDriver::Request));

        $this->assertTrue($client->getFlag('dash'), 'served the snapshot the concurrent refresh published');
        $this->assertCount(2, $this->reflag->requests('/flags'), 'no cold-start refetch');
        $this->assertSame(2, $client->flagStateVersion());
    }

    public function testOlderServerVersionCountsAsRevalidation(): void
    {
        $this->reflag->flags([Flags::boolean('dash')], 5)->flags([Flags::boolean('dash', ['nobody'])], 4);
        $client = $this->request();
        $this->assertTrue($client->getFlag('dash'));
        $this->clock->advance(61);
        $client->terminate();
        $this->assertCount(2, $this->reflag->requests('/flags'), 'revalidated against a lagging replica');

        $client = $this->request();
        $this->assertTrue($client->getFlag('dash'), 'kept the newer definitions');
        $this->clock->advance(2);
        $client->terminate();
        $this->assertCount(2, $this->reflag->requests('/flags'), 'no refetch loop');

        $this->reflag->flags([Flags::boolean('dash')], 5);
        $this->assertFalse($client->refreshFlags(waitForVersion: 6), 'the target version was not reached');
    }

    public function testEvictedSequenceCounterKeepsDraining(): void
    {
        $this->reflag->flags([]);
        $this->store->put($this->prefix() . 'events:cursor', 5000);
        $this->store->put($this->prefix() . 'events:last-drain', (float) $this->clock->now()->format('U'));

        $client = $this->request(['telemetryDriver' => TelemetryDriver::Cache]);
        $client->updateUser('u1');
        $client->terminate();
        $this->assertSame(1, $client->drainTelemetry());
        $this->assertSame('u1', $this->reflag->events()[0]['userId']);
    }

    public function testUnexpectedSendErrorsCountAsDropped(): void
    {
        $http = new class implements \Psr\Http\Client\ClientInterface {
            public function sendRequest(\Psr\Http\Message\RequestInterface $request): \Psr\Http\Message\ResponseInterface
            {
                throw new \RuntimeException('proxy misconfigured');
            }
        };
        $client = $this->request(['httpClient' => $http, 'batchSize' => 1]);
        $client->updateUser('u1');
        $client->updateUser('u2');
        $client->flush();
        $this->assertSame(2, $client->droppedEvents());
    }

    public function testEventDroppedWhileQueueIsFullIsNotMarkedSeen(): void
    {
        $this->reflag->flags([]);
        $client = $this->request(['maxPendingEvents' => 1]);
        $client->updateUser('u1');
        $client->updateUser('u2');
        $client->flush();
        $client->updateUser('u2');
        $client->flush();
        $this->assertSame(['u1', 'u2'], array_column($this->reflag->events(), 'userId'));
    }
}
