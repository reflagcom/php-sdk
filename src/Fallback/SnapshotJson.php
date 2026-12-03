<?php

declare(strict_types=1);

namespace Reflag\Fallback;

use InvalidArgumentException;
use JsonException;
use Reflag\Internal\Collection;
use Reflag\Internal\Json;
use RuntimeException;
use stdClass;

/**
 * Helpers for providers that store the snapshot as a JSON document. Nested JSON objects are
 * kept as stdClass so that `{}` and `[]` variant values round-trip exactly.
 */
final class SnapshotJson
{
    /** Default folder for object-store and disk providers. */
    public const DEFAULT_PREFIX = 'reflag/flags-fallback';

    /** `flags-fallback-v2-{hash prefix}.json`, validating that the namespace is a SHA-256 digest. */
    public static function fileName(string $namespace): string
    {
        return 'flags-fallback-v2-' . self::shortNamespace($namespace) . '.json';
    }

    /** The object name under a prefix, for example `reflag/flags-fallback/flags-fallback-v2-….json`. */
    public static function objectName(string $prefix, string $namespace): string
    {
        $prefix = trim($prefix, '/');

        return ($prefix === '' ? '' : $prefix . '/') . self::fileName($namespace);
    }

    public static function shortNamespace(string $namespace): string
    {
        if (preg_match('/^[a-f0-9]{64}$/', $namespace) !== 1) {
            throw new InvalidArgumentException('Invalid Reflag fallback namespace');
        }

        return substr($namespace, 0, 16);
    }

    public static function encode(array $snapshot): string
    {
        return Json::encode($snapshot);
    }

    public static function version(?array $snapshot): int
    {
        $version = $snapshot['flagStateVersion'] ?? null;

        return ($snapshot['schemaVersion'] ?? null) === 2 && Collection::isVersion($version) ? $version : -1;
    }

    /** @return array<string, mixed>|null */
    public static function decode(?string $contents): ?array
    {
        if ($contents === null || $contents === '') {
            return null;
        }

        try {
            $snapshot = Json::decode($contents);
        } catch (JsonException) {
            throw new RuntimeException('The Reflag fallback snapshot is not valid JSON');
        }

        return $snapshot instanceof stdClass ? get_object_vars($snapshot) : null;
    }
}
