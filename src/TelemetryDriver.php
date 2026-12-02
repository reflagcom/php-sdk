<?php

declare(strict_types=1);

namespace Reflag;

/** How queued telemetry reaches Reflag. */
enum TelemetryDriver: string
{
    /** Use the shared store's buffer when it supports atomic increments, otherwise per-request. */
    case Auto = 'auto';

    /**
     * Each request appends its batch to the shared store. Batches are drained to Reflag by
     * `reflag:flush` (or {@see ReflagClient::drainTelemetry()}) and opportunistically after a
     * response once the flush interval has passed.
     */
    case Cache = 'cache';

    /** Each request sends its own batch, after the response when the framework allows it. */
    case Request = 'request';
}
