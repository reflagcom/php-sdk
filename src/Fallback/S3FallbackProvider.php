<?php

declare(strict_types=1);

namespace Reflag\Fallback;

use Reflag\Contracts\FlagsFallbackProvider;
use Throwable;

/**
 * Stores the snapshot in Amazon S3 (or an S3-compatible service) using an `Aws\S3\S3Client`
 * from aws/aws-sdk-php.
 */
final class S3FallbackProvider implements FlagsFallbackProvider
{
    public const DEFAULT_KEY_PREFIX = SnapshotJson::DEFAULT_PREFIX;

    /** @param \Aws\S3\S3Client|object $client */
    public function __construct(
        private readonly object $client,
        private readonly string $bucket,
        private readonly string $keyPrefix = self::DEFAULT_KEY_PREFIX,
    ) {
        if ($bucket === '') {
            throw new \InvalidArgumentException('An S3 bucket is required');
        }
    }

    public function key(string $namespace): string
    {
        return SnapshotJson::objectName($this->keyPrefix, $namespace);
    }

    public function load(string $namespace): ?array
    {
        try {
            $result = $this->client->getObject(['Bucket' => $this->bucket, 'Key' => $this->key($namespace)]);
        } catch (Throwable $error) {
            if (self::isNotFound($error)) {
                return null;
            }

            throw $error;
        }

        return SnapshotJson::decode((string) $result['Body']);
    }

    public function save(string $namespace, array $snapshot): void
    {
        $this->client->putObject([
            'Bucket' => $this->bucket,
            'Key' => $this->key($namespace),
            'Body' => SnapshotJson::encode($snapshot),
            'ContentType' => 'application/json',
        ]);
    }

    private static function isNotFound(Throwable $error): bool
    {
        if (method_exists($error, 'getAwsErrorCode') && in_array($error->getAwsErrorCode(), ['NoSuchKey', 'NotFound'], true)) {
            return true;
        }

        return method_exists($error, 'getStatusCode') && $error->getStatusCode() === 404;
    }
}
