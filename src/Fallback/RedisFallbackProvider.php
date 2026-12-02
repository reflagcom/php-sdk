<?php

declare(strict_types=1);

namespace Reflag\Fallback;

use InvalidArgumentException;
use Reflag\Contracts\FlagsFallbackProvider;

/**
 * Stores the snapshot in Redis. Accepts a phpredis `\Redis` instance, a Predis client, or a
 * Laravel Redis connection: anything with `get($key)` and `set($key, $value)`.
 */
final class RedisFallbackProvider implements FlagsFallbackProvider
{
    public const DEFAULT_KEY_PREFIX = 'reflag:flags-fallback';

    private readonly string $keyPrefix;

    public function __construct(private readonly object $redis, string $keyPrefix = self::DEFAULT_KEY_PREFIX)
    {
        if (!method_exists($redis, 'get') && !method_exists($redis, '__call')) {
            throw new InvalidArgumentException('The Redis client must support get() and set()');
        }

        $this->keyPrefix = rtrim(trim($keyPrefix) === '' ? self::DEFAULT_KEY_PREFIX : trim($keyPrefix), ':');
    }

    public function key(string $namespace): string
    {
        return $this->keyPrefix . ':v2:' . SnapshotJson::shortNamespace($namespace);
    }

    public function load(string $namespace): ?array
    {
        $value = $this->redis->get($this->key($namespace));

        return SnapshotJson::decode(is_string($value) ? $value : null);
    }

    public function save(string $namespace, array $snapshot): void
    {
        $this->redis->set($this->key($namespace), SnapshotJson::encode($snapshot));
    }
}
