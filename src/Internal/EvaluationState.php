<?php

declare(strict_types=1);

namespace Reflag\Internal;

use DateTimeImmutable;

/** @internal Per-evaluation memoization of flag and segment results. */
final class EvaluationState
{
    /** @var array<string, array> */
    public array $flags = [];

    /** @var array<string, array{bool, list<array>, list<array>}> */
    public array $segments = [];

    /** @param array<string, string|list<string>> $context */
    public function __construct(public readonly array $context, public readonly DateTimeImmutable $now)
    {
    }
}
