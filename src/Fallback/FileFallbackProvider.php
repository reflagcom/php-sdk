<?php

declare(strict_types=1);

namespace Reflag\Fallback;

use InvalidArgumentException;
use Reflag\Contracts\FlagsFallbackProvider;
use RuntimeException;

/**
 * Stores the snapshot as a private JSON file, replaced atomically. Atomic replacement prevents
 * partial files, not stale writes from other servers: use one writer per path, or a shared
 * provider (Redis, S3, GCS, Azure Blob) for fleets.
 */
final class FileFallbackProvider implements FlagsFallbackProvider
{
    public function __construct(private readonly string $directory)
    {
        if ($directory === '') {
            throw new InvalidArgumentException('The fallback directory must not be empty');
        }
    }

    public function load(string $namespace): ?array
    {
        $path = $this->path($namespace);
        if (!is_file($path)) {
            return null;
        }

        $contents = @file_get_contents($path);
        if ($contents === false) {
            throw new RuntimeException('Could not read the Reflag fallback file');
        }

        return SnapshotJson::decode($contents);
    }

    public function save(string $namespace, array $snapshot): void
    {
        $path = $this->path($namespace);
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0700, true) && !is_dir($this->directory)) {
            throw new RuntimeException('Could not create the Reflag fallback directory');
        }

        $temporary = @tempnam($this->directory, '.reflag-');
        if ($temporary === false) {
            throw new RuntimeException('Could not create a temporary Reflag fallback file');
        }

        try {
            chmod($temporary, 0600);
            if (@file_put_contents($temporary, SnapshotJson::encode($snapshot), LOCK_EX) === false) {
                throw new RuntimeException('Could not write the Reflag fallback file');
            }

            if (!@rename($temporary, $path)) {
                throw new RuntimeException('Could not replace the Reflag fallback file');
            }
        } finally {
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }

    private function path(string $namespace): string
    {
        return rtrim($this->directory, '/\\') . DIRECTORY_SEPARATOR . SnapshotJson::fileName($namespace);
    }
}
