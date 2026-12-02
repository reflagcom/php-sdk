<?php

declare(strict_types=1);

namespace Reflag\Laravel;

use Illuminate\Contracts\Filesystem\Filesystem;
use Reflag\Contracts\FlagsFallbackProvider;
use Reflag\Fallback\SnapshotJson;

/** Stores the fallback snapshot on a Laravel filesystem disk (local, S3, GCS, Azure, …). */
final class DiskFallbackProvider implements FlagsFallbackProvider
{
    public function __construct(private readonly Filesystem $disk, private readonly string $prefix = SnapshotJson::DEFAULT_PREFIX)
    {
    }

    public function path(string $namespace): string
    {
        return SnapshotJson::objectName($this->prefix, $namespace);
    }

    public function load(string $namespace): ?array
    {
        $path = $this->path($namespace);

        return $this->disk->exists($path) ? SnapshotJson::decode($this->disk->get($path)) : null;
    }

    public function save(string $namespace, array $snapshot): void
    {
        $this->disk->put($this->path($namespace), SnapshotJson::encode($snapshot), ['visibility' => 'private']);
    }
}
