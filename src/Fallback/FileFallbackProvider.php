<?php

declare(strict_types=1);

namespace Reflag\Fallback;

use InvalidArgumentException;
use Reflag\Contracts\FlagsFallbackProvider;
use RuntimeException;

/** Stores snapshots in private, atomically replaced files with a per-namespace writer lock. */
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
        return SnapshotJson::decode(self::read($this->path($namespace)));
    }

    private static function read(string $path): ?string
    {
        clearstatcache(true, $path);
        if (!is_file($path)) {
            return null;
        }

        $contents = @file_get_contents($path);
        if ($contents === false) {
            throw new RuntimeException('Could not read the Reflag fallback file');
        }

        return $contents;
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

            // Keep the lock file in place: deleting it can split writers across inodes.
            $lock = @fopen($path . '.write-lock', 'c+b');
            if ($lock === false) {
                throw new RuntimeException('Could not open the Reflag fallback writer lock');
            }
            try {
                self::lock($lock);
                $current = self::read($path);
                try {
                    $stored = SnapshotJson::decode($current);
                } catch (RuntimeException) {
                    $stored = null; // A corrupt snapshot must not block recovery.
                }
                if (SnapshotJson::version($snapshot) < SnapshotJson::version($stored)) {
                    return;
                }
                if (!@rename($temporary, $path)) {
                    throw new RuntimeException('Could not replace the Reflag fallback file');
                }
            } finally {
                fclose($lock);
            }
        } finally {
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }

    /** @param resource $lock */
    private static function lock($lock): void
    {
        for ($attempt = 0; ; ++$attempt) {
            if (flock($lock, LOCK_EX | LOCK_NB, $wouldBlock)) {
                return;
            }
            if (!$wouldBlock || $attempt >= 100) {
                throw new RuntimeException('Could not acquire the Reflag fallback writer lock');
            }
            usleep(20000);
        }
    }

    private function path(string $namespace): string
    {
        return rtrim($this->directory, '/\\') . DIRECTORY_SEPARATOR . SnapshotJson::fileName($namespace);
    }
}
