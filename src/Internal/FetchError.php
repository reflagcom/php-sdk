<?php

declare(strict_types=1);

namespace Reflag\Internal;

use RuntimeException;

/** @internal A failed request. Messages never contain response bodies or credentials. */
final class FetchError extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly bool $retryable,
        public readonly ?float $retryAfter = null,
        public readonly ?int $status = null,
    ) {
        parent::__construct($message);
    }
}
