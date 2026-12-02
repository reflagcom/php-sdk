<?php

declare(strict_types=1);

namespace Reflag\Internal;

use DateTimeImmutable;
use DateTimeZone;
use Psr\Clock\ClockInterface;

/** @internal */
final class SystemClock implements ClockInterface
{
    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }
}
