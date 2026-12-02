<?php

declare(strict_types=1);

namespace Reflag\Contracts;

/**
 * Durable storage for the last accepted flag definitions, used only when the shared store is
 * empty and Reflag is unreachable.
 *
 * Snapshots are schema-2 envelopes: `schemaVersion`, `savedAt`, `flagStateVersion`, optional
 * `source`, `flags` and `segments`. The namespace is a SHA-256 hex digest that identifies the
 * credential and endpoint without revealing them. Providers must not log or store credentials.
 */
interface FlagsFallbackProvider
{
    /** @return array<string, mixed>|null The stored snapshot, or null when there is none. */
    public function load(string $namespace): ?array;

    /** @param array<string, mixed> $snapshot */
    public function save(string $namespace, array $snapshot): void;
}
