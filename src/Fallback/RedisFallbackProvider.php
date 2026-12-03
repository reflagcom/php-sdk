<?php

declare(strict_types=1);

namespace Reflag\Fallback;

use Illuminate\Redis\Connections\PhpRedisConnection;
use InvalidArgumentException;
use Redis;
use RedisCluster;
use Reflag\Contracts\FlagsFallbackProvider;
use RuntimeException;

/**
 * Stores the snapshot in Redis. Accepts a phpredis `\Redis` instance, a Predis client, or a
 * Laravel Redis connection. Custom clients must support `get($key)` and
 * `eval($script, $numKeys, ...$arguments)` with the Predis argument order.
 */
final class RedisFallbackProvider implements FlagsFallbackProvider
{
    public const DEFAULT_KEY_PREFIX = 'reflag:flags-fallback';

    private const SAVE_SNAPSHOT = <<<'LUA'
        local current = redis.call('GET', KEYS[1])
        if current then
            local ok, snapshot = pcall(cjson.decode, current)
            if ok and type(snapshot) == 'table' and snapshot.schemaVersion == 2 then
                local version = snapshot.flagStateVersion
                if type(version) == 'number' and version >= 0
                    and version <= 9007199254740991 and version % 1 == 0
                    and version > tonumber(ARGV[2]) then
                    return 0
                end
            end
        end
        redis.call('SET', KEYS[1], ARGV[1])
        return 1
        LUA;

    private readonly string $keyPrefix;

    public function __construct(private readonly object $redis, string $keyPrefix = self::DEFAULT_KEY_PREFIX)
    {
        if (!is_callable([$redis, 'get']) || !is_callable([$redis, 'eval'])) {
            throw new InvalidArgumentException('The Redis client must support get() and eval()');
        }

        $client = $redis instanceof PhpRedisConnection ? $redis->client() : $redis;
        if (($client instanceof Redis || $client instanceof RedisCluster) &&
            ($client->getOption(Redis::OPT_SERIALIZER) !== Redis::SERIALIZER_NONE ||
             (defined('Redis::OPT_COMPRESSION') && $client->getOption(Redis::OPT_COMPRESSION) !== Redis::COMPRESSION_NONE))) {
            throw new InvalidArgumentException('Use a phpredis fallback connection without serialization or compression');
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
        $arguments = [$this->key($namespace), SnapshotJson::encode($snapshot), (string) SnapshotJson::version($snapshot)];
        // Native phpredis and the Laravel/Predis clients use different EVAL argument orders.
        $result = $this->redis instanceof Redis || $this->redis instanceof RedisCluster
            ? $this->redis->eval(self::SAVE_SNAPSHOT, $arguments, 1)
            : $this->redis->eval(self::SAVE_SNAPSHOT, 1, ...$arguments);
        if ($result !== 0 && $result !== 1) {
            throw new RuntimeException('Could not save the Reflag fallback snapshot to Redis');
        }
    }
}
