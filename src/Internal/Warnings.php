<?php

declare(strict_types=1);

namespace Reflag\Internal;

use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Rate-limited warnings, so a misconfiguration does not flood logs. Messages must never contain
 * credentials, request bodies or raw context values.
 *
 * @internal
 */
final class Warnings
{
    private const WINDOW = 60.0;

    /** @var array<string, float> */
    private array $last = [];

    public function __construct(private readonly LoggerInterface $logger, private readonly ClockInterface $clock)
    {
    }

    public function logger(): LoggerInterface
    {
        return $this->logger;
    }

    /** @param array<string, mixed> $context */
    public function warn(string $identity, string $message, array $context = []): void
    {
        $now = (float) $this->clock->now()->format('U.u');
        if (isset($this->last[$identity]) && $now - $this->last[$identity] < self::WINDOW) {
            return;
        }

        $this->last[$identity] = $now;
        if (count($this->last) > 1000) {
            $this->last = array_slice($this->last, 500, null, true);
        }

        $this->logger->warning($message, $context);
    }
}
