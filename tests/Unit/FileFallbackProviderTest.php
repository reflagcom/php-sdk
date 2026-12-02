<?php

declare(strict_types=1);

namespace Reflag\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Reflag\Fallback\FileFallbackProvider;

final class FileFallbackProviderTest extends TestCase
{
    public function testFileFallbackKeepsNewerSnapshotsAndRecoversFromCorruption(): void
    {
        $directory = sys_get_temp_dir() . '/reflag-fallback-' . bin2hex(random_bytes(8));
        $first = new FileFallbackProvider($directory);
        $second = new FileFallbackProvider($directory);
        $namespace = hash('sha256', 'file-fallback-order');
        $snapshot = ['schemaVersion' => 2, 'savedAt' => '2026-03-01T00:00:00Z', 'flags' => [], 'segments' => []];
        $newer = [...$snapshot, 'flagStateVersion' => 10];
        $later = [...$snapshot, 'savedAt' => '2026-03-02T00:00:00Z'];

        try {
            $first->save($namespace, $newer);
            $second->save($namespace, [...$later, 'flagStateVersion' => 9]);
            $second->save($namespace, $later);
            $this->assertSame($newer, $first->load($namespace));

            $refreshed = [...$later, 'flagStateVersion' => 10];
            $second->save($namespace, $refreshed);
            $this->assertSame($refreshed, $first->load($namespace));
            $next = [...$later, 'flagStateVersion' => 11];
            $first->save($namespace, $next);
            $this->assertSame($next, $second->load($namespace));

            $files = glob($directory . '/*.json');
            $this->assertCount(1, $files);
            file_put_contents($files[0], '{corrupt');
            $second->save($namespace, $snapshot);
            $this->assertSame($snapshot, $first->load($namespace));
            $this->assertSame([], glob($directory . '/.reflag-*'));
        } finally {
            array_map('unlink', glob($directory . '/*') ?: []);
            array_map('unlink', glob($directory . '/.reflag-*') ?: []);
            rmdir($directory);
        }
    }
}
