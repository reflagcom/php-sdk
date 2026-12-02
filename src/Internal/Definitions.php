<?php

declare(strict_types=1);

namespace Reflag\Internal;

use Closure;
use InvalidArgumentException;
use Psr\Clock\ClockInterface;
use Reflag\ClientStatus;
use Reflag\Contracts\FlagsFallbackProvider;
use Reflag\Contracts\SharedStore;
use stdClass;
use Throwable;

/**
 * Flag definitions shared between requests through a {@see SharedStore}.
 *
 * The store holds a small `meta` record and the snapshot it points to:
 *
 *   meta = {id, version, etag, fetchedAt, source, failures, attemptAt}
 *   snapshot:{id} = {flags, segments, version, source}
 *
 * Reads never wait for the network once a snapshot exists. A snapshot older than the refresh
 * interval is revalidated after the response (conditional GET), by one process at a time.
 * Only a cold store makes a request fetch synchronously, and only one process does so.
 *
 * @internal
 */
final class Definitions
{
    /** Process-level memo of prepared collections, keyed by store prefix, for long-running workers. */
    private static array $memo = [];

    private ?array $meta = null;

    private bool $metaLoaded = false;

    private float $metaCheckedAt = 0.0;

    private ?Collection $collection = null;

    private ClientStatus $status = ClientStatus::New;

    private readonly Closure $sleep;

    public function __construct(
        private readonly ?Transport $transport,
        private readonly SharedStore $store,
        private readonly string $prefix,
        private readonly string $namespace,
        private readonly ?FlagsFallbackProvider $fallback,
        private readonly float $refreshInterval,
        private readonly float $minRefreshInterval,
        private readonly float $fetchTimeout,
        private readonly int $fetchRetries,
        private readonly float $coldStartWait,
        private readonly ClockInterface $clock,
        private readonly Warnings $warnings,
        ?Closure $sleep = null,
    ) {
        $this->sleep = $sleep ?? static fn (float $seconds) => usleep((int) ($seconds * 1000000));
    }

    public function status(): ClientStatus
    {
        return $this->transport === null ? ClientStatus::Offline : $this->status;
    }

    public function meta(): ?array
    {
        return $this->metaLoaded ? $this->meta : null;
    }

    /** The current collection, loading it (and fetching into a cold store) on first use. */
    public function current(): ?Collection
    {
        if ($this->transport === null) {
            return null;
        }

        $meta = $this->loadMeta();
        if ($meta === null) {
            $this->coldStart();
            $meta = $this->loadMeta(true);
        }

        if ($meta === null || $meta['id'] === null) {
            $this->status = ClientStatus::Degraded;

            return null;
        }

        $collection = $this->collectionFor($meta);
        if ($collection === null) {
            // The snapshot was evicted from the store; start over.
            $this->store->delete($this->prefix . 'meta');
            $this->coldStart();
            $meta = $this->loadMeta(true);
            $collection = $meta !== null && $meta['id'] !== null ? $this->collectionFor($meta) : null;
        }

        $this->status = match (true) {
            $collection === null => ClientStatus::Degraded,
            $collection->source === 'live' => ClientStatus::Ready,
            default => ClientStatus::Fallback,
        };

        return $collection;
    }

    /** Whether the loaded snapshot is due for revalidation. */
    public function isStale(): bool
    {
        $meta = $this->meta();

        return $meta !== null && $this->now() - (float) $meta['fetchedAt'] >= $this->refreshInterval;
    }

    /**
     * Revalidates a stale snapshot without blocking other processes. Intended to run after the
     * response has been sent. Failed attempts back off exponentially, up to one minute.
     */
    public function refreshIfStale(): void
    {
        if ($this->transport === null || !$this->metaLoaded) {
            return;
        }

        $meta = $this->loadMeta(true);
        if ($meta === null) {
            return;
        }

        $now = $this->now();
        if ($now - (float) $meta['fetchedAt'] < $this->refreshInterval) {
            return;
        }

        $backoff = $meta['failures'] > 0 ? min(2 ** $meta['failures'], 60) : $this->minRefreshInterval;
        if ($now - (float) $meta['attemptAt'] < $backoff) {
            return;
        }

        $release = $this->store->lock($this->prefix . 'refresh', (int) ceil($this->fetchTimeout * 2 + 5));
        if ($release === null) {
            return;
        }

        try {
            $this->fetch(null, 0);
        } finally {
            $release();
        }
    }

    /**
     * Fetches definitions now, for scheduled refreshes, push notifications and explicit calls.
     * With a target version the request is unconditional and asks the server to wait for it.
     */
    public function refresh(?int $waitForVersion = null, ?int $retries = null): bool
    {
        if ($this->transport === null) {
            return false;
        }

        if ($waitForVersion !== null && !Collection::isVersion($waitForVersion)) {
            throw new InvalidArgumentException('waitForVersion must be a non-negative integer');
        }

        $release = $this->waitForLock();
        try {
            return $this->fetch($waitForVersion, $retries ?? $this->fetchRetries);
        } finally {
            if ($release !== null) {
                $release();
            }
        }
    }

    private function coldStart(): void
    {
        $release = $this->waitForLock();
        if ($release === null) {
            // Another process is still fetching. Serve defaults rather than stampede Reflag.
            return;
        }

        try {
            if ($this->loadMeta(true) !== null) {
                return;
            }

            if ($this->fetch(null, 0)) {
                return;
            }

            $this->loadFallback();
        } finally {
            $release();
        }
    }

    /** Waits up to the cold-start budget for the refresh lock, polling the store meanwhile. */
    private function waitForLock(): ?Closure
    {
        $lockSeconds = (int) ceil($this->fetchTimeout * 2 + 5);
        $deadline = $this->now() + $this->coldStartWait;
        while (true) {
            $release = $this->store->lock($this->prefix . 'refresh', $lockSeconds);
            if ($release !== null || $this->now() >= $deadline) {
                return $release;
            }

            ($this->sleep)(0.05);
        }
    }

    /** One refresh operation: conditional when possible, with bounded retries. */
    private function fetch(?int $waitForVersion, int $retries): bool
    {
        $meta = $this->loadMeta(true);
        if ($waitForVersion !== null && $meta !== null && $meta['source'] === 'live' && ($meta['version'] ?? -1) >= $waitForVersion) {
            return true;
        }

        // Only a live snapshot's own validator may be sent; fallbacks always refetch in full.
        $etag = $waitForVersion === null && $meta !== null && $meta['source'] === 'live' ? $meta['etag'] : null;
        $recovered = false;
        $attempt = 0;
        while (true) {
            try {
                $response = $this->transport->fetchFlags($etag, $waitForVersion);
                if ($response === null) {
                    if ($etag === null) {
                        // A 304 without a validator proves nothing. Recover once, unconditionally.
                        if ($recovered) {
                            throw new FetchError('Reflag returned 304 for an unconditional request', false);
                        }

                        $recovered = true;
                        continue;
                    }

                    $this->revalidated($etag);

                    return true;
                }

                return $this->accept($response['body'], $response['etag']);
            } catch (FetchError $error) {
                if ($error->retryable && $attempt < $retries) {
                    ($this->sleep)($this->retryDelay($attempt++, $error));
                    continue;
                }

                $this->warnings->warn('fetch:' . ($error->status ?? 'network'), 'Failed to fetch Reflag flag definitions: {error}', ['error' => $error->getMessage()]);
            } catch (InvalidArgumentException) {
                $this->warnings->warn('fetch:invalid', 'Reflag returned invalid flag definitions; keeping the current snapshot');
            }

            $this->recordFailure();

            return false;
        }
    }

    private function accept(stdClass $body, ?string $etag): bool
    {
        if (($body->protocolVersion ?? null) !== 2 || !Collection::isVersion($body->flagStateVersion ?? null)) {
            throw new InvalidArgumentException('Unsupported protocol version');
        }

        $version = $body->flagStateVersion;
        $collection = Collection::prepare($body, $version);
        $current = $this->loadMeta(true);
        if ($current !== null && $current['source'] === 'live' && $current['version'] !== null && $version < $current['version']) {
            // An older response must never replace newer definitions.
            $this->warnings->warn('fetch:regression', 'Ignoring Reflag flag definitions older than the cached snapshot');

            return true;
        }

        $id = $this->publish($collection, $this->fallback === null ? $etag : null, $this->now());

        if ($this->fallback !== null) {
            try {
                $this->fallback->save($this->namespace, self::snapshotEnvelope($collection, $this->clock));
                // The validator becomes usable only once the durable copy is saved, so a failed
                // save is retried by the next (unconditional) refresh.
                $meta = $this->loadMeta(true);
                if ($meta !== null && $meta['id'] === $id) {
                    $meta['etag'] = $etag;
                    $this->writeMeta($meta);
                }
            } catch (Throwable $error) {
                $this->warnings->warn('fallback:save', 'Failed to save Reflag fallback snapshot: {error}', ['error' => $error::class]);
            }
        }

        return true;
    }

    /** Publishes a collection as the shared snapshot and removes the one it replaces. */
    private function publish(Collection $collection, ?string $etag, float $fetchedAt): string
    {
        $id = bin2hex(random_bytes(8));
        $this->store->put($this->prefix . 'snapshot:' . $id, [
            'flags' => $collection->flags,
            'segments' => $collection->segments,
            'version' => $collection->version,
            'source' => $collection->source,
        ]);
        $previous = $this->loadMeta(true);
        $this->writeMeta([
            'id' => $id,
            'version' => $collection->version,
            'etag' => $etag,
            'fetchedAt' => $fetchedAt,
            'source' => $collection->source,
            'failures' => 0,
            'attemptAt' => $this->now(),
        ]);
        if ($previous !== null && $previous['id'] !== null && $previous['id'] !== $id) {
            $this->store->delete($this->prefix . 'snapshot:' . $previous['id']);
        }

        self::$memo[$this->prefix] = [$id, $collection];
        $this->collection = $collection;

        return $id;
    }

    private function revalidated(string $etag): void
    {
        $meta = $this->loadMeta(true);
        // Only refresh freshness for the snapshot this validator belongs to.
        if ($meta !== null && $meta['etag'] === $etag) {
            $meta['fetchedAt'] = $this->now();
            $meta['attemptAt'] = $meta['fetchedAt'];
            $meta['failures'] = 0;
            $this->writeMeta($meta);
        }
    }

    private function recordFailure(): void
    {
        $meta = $this->loadMeta(true) ?? [
            'id' => null, 'version' => null, 'etag' => null, 'fetchedAt' => 0.0,
            'source' => 'none', 'failures' => 0, 'attemptAt' => 0.0,
        ];
        $meta['failures'] = min($meta['failures'] + 1, 10);
        $meta['attemptAt'] = $this->now();
        $this->writeMeta($meta);
    }

    /**
     * Startup fallback, used only when the store is empty and the live fetch failed (which has
     * already been recorded as a failure).
     */
    private function loadFallback(): void
    {
        if ($this->fallback === null) {
            return;
        }

        try {
            $snapshot = $this->fallback->load($this->namespace);
            if ($snapshot === null) {
                return;
            }

            $collection = self::fromEnvelope($snapshot);
            $this->publish($collection, null, 0.0);
            $meta = $this->loadMeta(true);
            $meta['failures'] = 1;
            $this->writeMeta($meta);
            $this->warnings->warn('fallback:used', 'Reflag is unreachable; using fallback flag definitions');
        } catch (Throwable $error) {
            $this->warnings->warn('fallback:load', 'Failed to load Reflag fallback snapshot: {error}', ['error' => $error::class]);
        }
    }

    /** @return array<string, mixed> */
    public static function snapshotEnvelope(Collection $collection, ClockInterface $clock): array
    {
        $envelope = [
            'schemaVersion' => 2,
            'savedAt' => $clock->now()->format('Y-m-d\TH:i:s.v\Z'),
        ];
        if ($collection->version !== null) {
            $envelope['flagStateVersion'] = $collection->version;
        }

        if ($collection->source === 'static') {
            $envelope['source'] = 'static';
        }

        return $envelope + $collection->toWire();
    }

    /** Validates a schema-2 fallback envelope. */
    public static function fromEnvelope(array $snapshot): Collection
    {
        // Round-trip through JSON so objects are stdClass, as on the wire.
        $snapshot = Json::decode(Json::encode(Json::copy($snapshot)));
        if (!$snapshot instanceof stdClass || ($snapshot->schemaVersion ?? null) !== 2 || !is_string($snapshot->savedAt ?? null)) {
            throw new InvalidArgumentException('Invalid schema-2 fallback snapshot');
        }

        $source = $snapshot->source ?? 'live';
        $version = $snapshot->flagStateVersion ?? null;
        $validVersion = $source === 'static' ? $version === null : Collection::isVersion($version);
        if (!in_array($source, ['live', 'static'], true) || !$validVersion) {
            throw new InvalidArgumentException('Invalid fallback snapshot metadata');
        }

        return Collection::prepare($snapshot, $version, $source === 'static' ? 'static' : 'fallback');
    }

    private function collectionFor(array $meta): ?Collection
    {
        if ($this->collection !== null && (self::$memo[$this->prefix][0] ?? null) === $meta['id']) {
            return $this->collection;
        }

        if (($memo = self::$memo[$this->prefix] ?? null) !== null && $memo[0] === $meta['id']) {
            return $this->collection = $memo[1];
        }

        $data = $this->store->get($this->prefix . 'snapshot:' . $meta['id']);
        if (!is_array($data)) {
            return null;
        }

        try {
            $collection = Collection::restore($data['flags'], $data['segments'], $data['version'], $data['source']);
        } catch (Throwable) {
            return null;
        }

        self::$memo[$this->prefix] = [$meta['id'], $collection];

        return $this->collection = $collection;
    }

    /**
     * Reads the meta record. Long-running processes re-read it at most once per second unless
     * forced; under PHP-FPM each request reads it once.
     */
    private function loadMeta(bool $force = false): ?array
    {
        $now = $this->now();
        if (!$force && $this->metaLoaded && $now - $this->metaCheckedAt < 1.0) {
            return $this->meta;
        }

        $meta = $this->store->get($this->prefix . 'meta');
        $this->meta = is_array($meta) && array_key_exists('id', $meta) ? $meta : null;
        $this->metaLoaded = true;
        $this->metaCheckedAt = $now;

        return $this->meta;
    }

    private function writeMeta(array $meta): void
    {
        $this->store->put($this->prefix . 'meta', $meta);
        $this->meta = $meta;
        $this->metaLoaded = true;
        $this->metaCheckedAt = $this->now();
    }

    private function retryDelay(int $attempt, FetchError $error): float
    {
        if ($error->retryAfter !== null) {
            return min($error->retryAfter, 30.0);
        }

        return (mt_rand(500, 1000) / 1000) * min(2 ** min($attempt, 5), 10);
    }

    private function now(): float
    {
        return (float) $this->clock->now()->format('U.u');
    }

    /** @internal For tests: forget prepared collections memoized in this process. */
    public static function clearMemo(): void
    {
        self::$memo = [];
    }
}
