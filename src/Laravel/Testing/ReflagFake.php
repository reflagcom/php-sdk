<?php

declare(strict_types=1);

namespace Reflag\Laravel\Testing;

use Closure;
use PHPUnit\Framework\Assert;
use Reflag\Contracts\ContextResolver;
use Reflag\ReflagClient;
use Reflag\ReflagOptions;

/**
 * An offline client for tests. Flags come from the given values (overrides); checks and
 * tracking are recorded instead of sent.
 */
class ReflagFake extends ReflagClient
{
    /** @var list<array<string, mixed>> */
    private array $events = [];

    /** @param array<string, mixed>|Closure $flags */
    public function __construct(array|Closure $flags = [], ?ContextResolver $contextResolver = null)
    {
        parent::__construct(
            new ReflagOptions(offline: true, flagOverrides: $flags, contextResolver: $contextResolver),
            function (array $events): void {
                array_push($this->events, ...$events);
            },
        );
    }

    /** @return list<array<string, mixed>> Every recorded event. */
    public function recorded(?string $type = null): array
    {
        $this->flush();

        return array_values(array_filter($this->events, static fn (array $event): bool => $type === null || $event['type'] === $type));
    }

    /** @param Closure(array): bool|null $callback Receives the check event. */
    public function assertFlagChecked(string $key, ?Closure $callback = null): void
    {
        Assert::assertNotEmpty(
            array_filter($this->recorded('feature-flag-event'), static fn (array $event): bool => $event['key'] === $key && ($callback === null || $callback($event))),
            "The flag [{$key}] was not checked.",
        );
    }

    public function assertFlagNotChecked(string $key): void
    {
        Assert::assertEmpty(
            array_filter($this->recorded('feature-flag-event'), static fn (array $event): bool => $event['key'] === $key),
            "The flag [{$key}] was checked.",
        );
    }

    /** @param array<string, mixed>|Closure(array): bool|null $attributes Expected attributes, or a callback receiving the event. */
    public function assertTracked(string $event, array|Closure|null $attributes = null): void
    {
        Assert::assertNotEmpty(
            array_filter($this->recorded('event'), static function (array $recorded) use ($event, $attributes): bool {
                if ($recorded['event'] !== $event) {
                    return false;
                }

                if ($attributes instanceof Closure) {
                    return $attributes($recorded);
                }

                return $attributes === null || array_intersect_key($recorded['attributes'] ?? [], $attributes) == $attributes;
            }),
            "The event [{$event}] was not tracked.",
        );
    }

    public function assertNotTracked(string $event): void
    {
        Assert::assertEmpty(
            array_filter($this->recorded('event'), static fn (array $recorded): bool => $recorded['event'] === $event),
            "The event [{$event}] was tracked.",
        );
    }

    public function assertNothingTracked(): void
    {
        Assert::assertEmpty($this->recorded('event'), 'Events were tracked.');
    }

    public function assertUserUpdated(string|int $userId): void
    {
        Assert::assertNotEmpty(
            array_filter($this->recorded('user'), static fn (array $event): bool => $event['userId'] === (string) $userId),
            "The user [{$userId}] was not updated.",
        );
    }

    public function assertCompanyUpdated(string|int $companyId): void
    {
        Assert::assertNotEmpty(
            array_filter($this->recorded('company'), static fn (array $event): bool => $event['companyId'] === (string) $companyId),
            "The company [{$companyId}] was not updated.",
        );
    }
}
