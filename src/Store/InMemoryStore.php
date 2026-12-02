<?php

declare(strict_types=1);

namespace Reflag\Store;

use Closure;
use Psr\Clock\ClockInterface;
use Reflag\Contracts\SharedStore;
use Reflag\Internal\SystemClock;

/**
 * Process-local storage. Suitable for CLI scripts, queue workers and long-running servers
 * (Octane, RoadRunner, Swoole). Under PHP-FPM each request starts empty, so configure a shared
 * store there instead.
 */
final class InMemoryStore implements SharedStore
{
    /** @var array<string, array{mixed, float|null}> */
    private array $values = [];

    /** @var array<string, float> */
    private array $locks = [];

    private readonly ClockInterface $clock;

    public function __construct(?ClockInterface $clock = null)
    {
        $this->clock = $clock ?? new SystemClock();
    }

    public function isShared(): bool
    {
        return false;
    }

    public function supportsAtomicOperations(): bool
    {
        return true;
    }

    public function get(string $key): mixed
    {
        if (!isset($this->values[$key])) {
            return null;
        }

        [$value, $expires] = $this->values[$key];
        if ($expires !== null && $expires <= $this->now()) {
            unset($this->values[$key]);

            return null;
        }

        return $value;
    }

    public function put(string $key, mixed $value, ?int $ttl = null): void
    {
        $this->values[$key] = [$value, $ttl === null ? null : $this->now() + $ttl];
    }

    public function add(string $key, mixed $value, int $ttl): bool
    {
        if ($this->get($key) !== null) {
            return false;
        }

        $this->put($key, $value, $ttl);

        return true;
    }

    public function increment(string $key): int
    {
        $value = (int) $this->get($key) + 1;
        $this->values[$key] = [$value, $this->values[$key][1] ?? null];

        return $value;
    }

    public function delete(string $key): void
    {
        unset($this->values[$key]);
    }

    public function lock(string $name, int $seconds): ?Closure
    {
        $now = $this->now();
        if (($this->locks[$name] ?? 0) > $now) {
            return null;
        }

        $this->locks[$name] = $now + $seconds;

        return function () use ($name): void {
            unset($this->locks[$name]);
        };
    }

    private function now(): float
    {
        return (float) $this->clock->now()->format('U.u');
    }
}
