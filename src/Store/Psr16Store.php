<?php

declare(strict_types=1);

namespace Reflag\Store;

use Closure;
use Psr\SimpleCache\CacheInterface;
use Reflag\Contracts\SharedStore;

/**
 * Adapts any PSR-16 cache. PSR-16 has no atomic add, increment or locks, so concurrent
 * refreshes are best-effort and the buffered telemetry driver is unavailable; telemetry is
 * sent per request instead. In Laravel the native cache store adapter is used automatically.
 */
final class Psr16Store implements SharedStore
{
    public function __construct(private readonly CacheInterface $cache)
    {
    }

    public function isShared(): bool
    {
        return true;
    }

    public function supportsAtomicOperations(): bool
    {
        return false;
    }

    public function get(string $key): mixed
    {
        return $this->cache->get(self::key($key));
    }

    public function put(string $key, mixed $value, ?int $ttl = null): void
    {
        $this->cache->set(self::key($key), $value, $ttl);
    }

    public function add(string $key, mixed $value, int $ttl): bool
    {
        if ($this->cache->has(self::key($key))) {
            return false;
        }

        return $this->cache->set(self::key($key), $value, $ttl);
    }

    public function increment(string $key): int
    {
        $value = (int) $this->cache->get(self::key($key)) + 1;
        $this->cache->set(self::key($key), $value);

        return $value;
    }

    public function delete(string $key): void
    {
        $this->cache->delete(self::key($key));
    }

    public function lock(string $name, int $seconds): ?Closure
    {
        $key = 'lock.' . $name;
        if (!$this->add($key, 1, $seconds)) {
            return null;
        }

        return fn () => $this->delete($key);
    }

    /** PSR-16 reserves {}()/\@: in keys. */
    private static function key(string $key): string
    {
        return strtr($key, ['{' => '_', '}' => '_', '(' => '_', ')' => '_', '/' => '_', '\\' => '_', '@' => '_', ':' => '.']);
    }
}
