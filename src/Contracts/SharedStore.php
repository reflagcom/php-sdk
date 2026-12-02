<?php

declare(strict_types=1);

namespace Reflag\Contracts;

/**
 * Storage shared between requests and worker processes: flag-definition snapshots, buffered
 * telemetry and dedupe markers. Values are PHP arrays and scalars.
 */
interface SharedStore
{
    /** Whether other processes see this store's writes. */
    public function isShared(): bool;

    /** Whether {@see increment()} and {@see add()} are atomic across processes. */
    public function supportsAtomicOperations(): bool;

    public function get(string $key): mixed;

    /** @param int|null $ttl Seconds; null stores without expiry. */
    public function put(string $key, mixed $value, ?int $ttl = null): void;

    /** Stores the value only when the key is absent. Returns whether it was stored. */
    public function add(string $key, mixed $value, int $ttl): bool;

    /** Increments an integer counter, creating it at 1, and returns the new value. */
    public function increment(string $key): int;

    public function delete(string $key): void;

    /** Tries once to acquire a lock, returning a release callback, or null when it is held. */
    public function lock(string $name, int $seconds): ?\Closure;
}
