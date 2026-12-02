<?php

declare(strict_types=1);

namespace Reflag;

use Closure;
use InvalidArgumentException;
use Psr\Clock\ClockInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Log\LoggerInterface;
use Reflag\Contracts\ContextResolver;
use Reflag\Contracts\FlagsFallbackProvider;
use Reflag\Contracts\SharedStore;

/**
 * Client configuration. Options passed here take precedence over environment variables
 * (REFLAG_SECRET_KEY, REFLAG_API_BASE_URL, REFLAG_OFFLINE, REFLAG_FLAGS_ENABLED,
 * REFLAG_FLAGS_DISABLED), which take precedence over defaults. Durations are in seconds.
 */
final class ReflagOptions
{
    public const DEFAULT_API_BASE_URL = 'https://front.reflag.com';

    public const DEFAULT_PUSH_URL = 'https://front.reflag.com/sse/server';

    /**
     * @param string|null                  $secretKey        Required unless offline.
     * @param string|null                  $apiBaseUrl       Defaults to https://front.reflag.com.
     * @param bool|null                    $offline          No network I/O, no fallback loading, no telemetry.
     * @param SharedStore|null             $store            Where definitions, telemetry batches and dedupe
     *                                                       markers are shared between requests. Without one,
     *                                                       state lives in process memory only.
     * @param TelemetryDriver              $telemetryDriver  Auto uses the shared store's buffer when the store
     *                                                       supports atomic increments, otherwise per-request.
     * @param array<string, mixed>|Closure $flagOverrides    Base overrides: a map of flag key to JSON value, or
     *                                                       a closure receiving the normalized context.
     * @param float                        $refreshInterval  Age after which a cached snapshot is refreshed in the
     *                                                       background (after the response is sent).
     * @param float                        $fetchTimeout     Timeout for flag-definition and telemetry requests.
     * @param int                          $fetchRetries     Extra attempts for scheduled and pushed refreshes.
     * @param float                        $coldStartWait    How long a request waits for another process that is
     *                                                       fetching definitions into an empty cache.
     */
    public function __construct(
        public readonly ?string $secretKey = null,
        public readonly ?string $apiBaseUrl = null,
        public readonly ?bool $offline = null,
        public readonly ?SharedStore $store = null,
        public readonly ?FlagsFallbackProvider $fallbackProvider = null,
        public readonly ?LoggerInterface $logger = null,
        public readonly ?ClientInterface $httpClient = null,
        public readonly ?ContextResolver $contextResolver = null,
        public readonly TelemetryDriver $telemetryDriver = TelemetryDriver::Auto,
        public readonly array|Closure $flagOverrides = [],
        public readonly ?string $pushUrl = null,
        public readonly float $refreshInterval = 60.0,
        public readonly float $minRefreshInterval = 1.0,
        public readonly float $fetchTimeout = 10.0,
        public readonly int $fetchRetries = 3,
        public readonly float $coldStartWait = 5.0,
        public readonly int $batchSize = 100,
        public readonly float $flushInterval = 10.0,
        public readonly int $maxPendingEvents = 10000,
        public readonly int $maxPendingBatches = 10000,
        public readonly float $dedupeWindow = 60.0,
        public readonly ?ClockInterface $clock = null,
    ) {
        foreach (['refreshInterval', 'fetchTimeout', 'flushInterval', 'dedupeWindow'] as $name) {
            if (!is_finite($this->{$name}) || $this->{$name} <= 0) {
                throw new InvalidArgumentException("{$name} must be a positive number of seconds");
            }
        }

        foreach (['minRefreshInterval', 'coldStartWait'] as $name) {
            if (!is_finite($this->{$name}) || $this->{$name} < 0) {
                throw new InvalidArgumentException("{$name} must be a non-negative number of seconds");
            }
        }

        if ($this->fetchRetries < 0) {
            throw new InvalidArgumentException('fetchRetries must not be negative');
        }

        foreach (['batchSize', 'maxPendingEvents', 'maxPendingBatches'] as $name) {
            if ($this->{$name} <= 0) {
                throw new InvalidArgumentException("{$name} must be a positive integer");
            }
        }
    }

    /** Returns a copy with the given options replaced. */
    public function with(mixed ...$changes): self
    {
        $values = get_object_vars($this);
        foreach ($changes as $name => $value) {
            if (!array_key_exists($name, $values)) {
                throw new InvalidArgumentException("Unknown Reflag option {$name}");
            }

            $values[$name] = $value;
        }

        return new self(...$values);
    }
}
