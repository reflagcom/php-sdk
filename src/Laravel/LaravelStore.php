<?php

declare(strict_types=1);

namespace Reflag\Laravel;

use Closure;
use Illuminate\Cache\ApcStore;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Cache\DynamoDbStore;
use Illuminate\Cache\MemcachedStore;
use Illuminate\Cache\NullStore;
use Illuminate\Cache\RedisStore;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository;
use Reflag\Contracts\SharedStore;

/** Uses a Laravel cache store for definitions, buffered telemetry and dedupe markers. */
final class LaravelStore implements SharedStore
{
    public function __construct(private readonly Repository $cache)
    {
    }

    public function isShared(): bool
    {
        $store = $this->store();

        return !$store instanceof ArrayStore && !$store instanceof NullStore;
    }

    public function supportsAtomicOperations(): bool
    {
        $store = $this->store();

        return $store instanceof RedisStore
            || $store instanceof MemcachedStore
            || $store instanceof DatabaseStore
            || $store instanceof DynamoDbStore
            || $store instanceof ApcStore;
    }

    public function get(string $key): mixed
    {
        return $this->cache->get($key);
    }

    public function put(string $key, mixed $value, ?int $ttl = null): void
    {
        if ($ttl === null) {
            $this->cache->forever($key, $value);
        } else {
            $this->cache->put($key, $value, $ttl);
        }
    }

    public function add(string $key, mixed $value, int $ttl): bool
    {
        return $this->cache->add($key, $value, $ttl);
    }

    public function increment(string $key): int
    {
        $value = $this->cache->increment($key);
        if ($value === false) {
            // Some stores (database, memcached, DynamoDB) do not create missing counters.
            $this->cache->add($key, 0);
            $value = $this->cache->increment($key);
        }

        return (int) $value;
    }

    public function delete(string $key): void
    {
        $this->cache->forget($key);
    }

    public function lock(string $name, int $seconds): ?Closure
    {
        $store = $this->store();
        if ($store instanceof LockProvider) {
            $lock = $store->lock($name, $seconds);

            return $lock->get() ? static fn () => $lock->release() : null;
        }

        $key = 'lock:' . $name;

        return $this->cache->add($key, 1, $seconds) ? fn () => $this->cache->forget($key) : null;
    }

    private function store(): object
    {
        return $this->cache->getStore();
    }
}
