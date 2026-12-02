<?php

declare(strict_types=1);

namespace Reflag\Fallback;

use Reflag\Contracts\FlagsFallbackProvider;

/**
 * Stores the snapshot in Google Cloud Storage using a `Google\Cloud\Storage\StorageClient`
 * from google/cloud-storage.
 */
final class GcsFallbackProvider implements FlagsFallbackProvider
{
    public const DEFAULT_KEY_PREFIX = SnapshotJson::DEFAULT_PREFIX;

    /** @param \Google\Cloud\Storage\StorageClient|object $client */
    public function __construct(
        private readonly object $client,
        private readonly string $bucket,
        private readonly string $keyPrefix = self::DEFAULT_KEY_PREFIX,
    ) {
        if ($bucket === '') {
            throw new \InvalidArgumentException('A Cloud Storage bucket is required');
        }
    }

    public function objectName(string $namespace): string
    {
        return SnapshotJson::objectName($this->keyPrefix, $namespace);
    }

    public function load(string $namespace): ?array
    {
        $object = $this->client->bucket($this->bucket)->object($this->objectName($namespace));
        if (!$object->exists()) {
            return null;
        }

        return SnapshotJson::decode($object->downloadAsString());
    }

    public function save(string $namespace, array $snapshot): void
    {
        $this->client->bucket($this->bucket)->upload(SnapshotJson::encode($snapshot), [
            'name' => $this->objectName($namespace),
            'metadata' => ['contentType' => 'application/json'],
        ]);
    }
}
