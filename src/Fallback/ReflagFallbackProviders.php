<?php

declare(strict_types=1);

namespace Reflag\Fallback;

use Psr\Http\Client\ClientInterface;
use Reflag\Contracts\FlagsFallbackProvider;

/**
 * Built-in fallback providers. A fallback is only read when the shared store is empty and
 * Reflag is unreachable, for example when a new deployment starts during an outage.
 */
final class ReflagFallbackProviders
{
    /** @param array<string, mixed> $flags Flag keys mapped to Booleans or JSON values. */
    public static function static(array $flags): StaticFallbackProvider
    {
        return new StaticFallbackProvider($flags);
    }

    public static function file(string $directory): FileFallbackProvider
    {
        return new FileFallbackProvider($directory);
    }

    /** @param \Redis|\Predis\ClientInterface|object $redis */
    public static function redis(object $redis, string $keyPrefix = RedisFallbackProvider::DEFAULT_KEY_PREFIX): RedisFallbackProvider
    {
        return new RedisFallbackProvider($redis, $keyPrefix);
    }

    /** @param \Aws\S3\S3Client|object $client */
    public static function s3(object $client, string $bucket, string $keyPrefix = S3FallbackProvider::DEFAULT_KEY_PREFIX): S3FallbackProvider
    {
        return new S3FallbackProvider($client, $bucket, $keyPrefix);
    }

    /** @param \Google\Cloud\Storage\StorageClient|object $client */
    public static function gcs(object $client, string $bucket, string $keyPrefix = GcsFallbackProvider::DEFAULT_KEY_PREFIX): GcsFallbackProvider
    {
        return new GcsFallbackProvider($client, $bucket, $keyPrefix);
    }

    public static function azureBlob(
        #[\SensitiveParameter] string $containerSasUrl,
        string $blobPrefix = AzureBlobFallbackProvider::DEFAULT_BLOB_PREFIX,
        ?ClientInterface $http = null,
    ): AzureBlobFallbackProvider {
        return new AzureBlobFallbackProvider($containerSasUrl, $blobPrefix, $http);
    }

    /** Any custom implementation, for symmetry in configuration code. */
    public static function custom(FlagsFallbackProvider $provider): FlagsFallbackProvider
    {
        return $provider;
    }
}
