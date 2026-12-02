<?php

declare(strict_types=1);

namespace Reflag;

use Closure;
use GuzzleHttp\Client;
use GuzzleHttp\Psr7\Request;
use InvalidArgumentException;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Reflag\Internal\Json;
use Throwable;

/**
 * Long-running push sync: listens to Reflag's server-sent events and refreshes the shared
 * store as soon as flags change, so every request sees updates within seconds.
 *
 * Run it as a daemon (Laravel: `php artisan reflag:listen` under Supervisor). It reconnects
 * with backoff, refreshes after every (re)connect to cover missed updates, and can drain
 * buffered telemetry while idle.
 */
final class FlagUpdatesListener
{
    /** Reflag sends a heartbeat every 30 seconds; allow for jitter and missed heartbeats. */
    private const INACTIVITY_TIMEOUT = 90.0;

    private const READ_TICK = 5.0;

    private const INITIAL_RECONNECT_DELAY = 10.0;

    private const MAX_RECONNECT_DELAY = 30.0;

    private readonly ClientInterface $http;

    private readonly LoggerInterface $logger;

    private readonly Closure $sleep;

    private float $reconnectDelay;

    private float $lastDrain = 0.0;

    public function __construct(
        private readonly ReflagClient $client,
        ?ClientInterface $http = null,
        ?LoggerInterface $logger = null,
        private readonly bool $drainTelemetry = true,
        ?Closure $sleep = null,
        private readonly float $initialReconnectDelay = self::INITIAL_RECONNECT_DELAY,
        private readonly float $maxReconnectDelay = self::MAX_RECONNECT_DELAY,
    ) {
        $this->reconnectDelay = $initialReconnectDelay;
        if ($client->isOffline()) {
            throw new InvalidArgumentException('Push sync is unavailable in offline mode');
        }

        $this->http = $http ?? new Client([
            'stream' => true,
            'connect_timeout' => 10,
            'read_timeout' => self::READ_TICK,
            'timeout' => 0,
            'http_errors' => false,
        ]);
        $this->logger = $logger ?? $client->options()->logger ?? new NullLogger();
        $this->sleep = $sleep ?? static fn (float $seconds) => usleep((int) ($seconds * 1000000));
    }

    /**
     * Runs until $shouldStop returns true (checked at least every few seconds) or $maxSeconds
     * elapse (0 = no limit).
     *
     * @param Closure(): bool|null                $shouldStop
     * @param Closure(string, array): void|null   $onEvent Receives 'connected', 'disconnected', 'updated' notifications.
     */
    public function run(?Closure $shouldStop = null, float $maxSeconds = 0, ?Closure $onEvent = null): void
    {
        $shouldStop ??= $this->neverStop(...);
        $started = microtime(true);
        $expired = static fn (): bool => $maxSeconds > 0 && microtime(true) - $started >= $maxSeconds;

        while (!$shouldStop() && !$expired()) {
            $this->connectAndRead(static fn (): bool => $shouldStop() || $expired(), $onEvent);
            if ($shouldStop() || $expired()) {
                break;
            }

            $onEvent?->__invoke('disconnected', ['retryIn' => $this->reconnectDelay]);
            $deadline = microtime(true) + $this->reconnectDelay;
            $this->reconnectDelay = min($this->reconnectDelay * 2, $this->maxReconnectDelay);
            while (microtime(true) < $deadline && !$shouldStop() && !$expired()) {
                $this->tick();
                ($this->sleep)(min(1.0, max(0.0, $deadline - microtime(true))));
            }
        }

        $this->client->drainTelemetry();
    }

    private function neverStop(): bool
    {
        return false;
    }

    /** Parses one SSE stream until it ends, stalls, or $stop returns true. Public for tests. */
    public function connectAndRead(Closure $stop, ?Closure $onEvent = null): void
    {
        $options = $this->client->options();
        $url = $options->pushUrl ?? $options->apiBaseUrl . 'sse/server';
        $headers = [
            'Authorization' => 'Bearer ' . $options->secretKey,
            'reflag-sdk-version' => Version::SDK_HEADER,
            'Accept' => 'text/event-stream',
            'Cache-Control' => 'no-cache',
        ];

        try {
            $response = $this->http->sendRequest(new Request('GET', $url, $headers));
        } catch (Throwable $error) {
            $this->logger->warning('Failed to connect to Reflag flag updates: {error}: {message}', ['error' => $error::class, 'message' => $error->getMessage()]);

            return;
        }

        if ($response->getStatusCode() !== 200) {
            $this->logger->warning('Reflag flag updates returned an invalid response: {status} {reason}', ['status' => $response->getStatusCode(), 'reason' => $response->getReasonPhrase()]);

            return;
        }

        $this->reconnectDelay = $this->initialReconnectDelay;
        $this->logger->debug('Reflag flag updates connection established');
        $onEvent?->__invoke('connected', []);
        // Cover updates missed while disconnected.
        $this->client->refreshFlags();

        $this->read($response->getBody(), $stop, $onEvent);
    }

    private function read(StreamInterface $body, Closure $stop, ?Closure $onEvent): void
    {
        $buffer = '';
        $event = 'message';
        $data = [];
        $lastActivity = microtime(true);
        try {
            while (!$stop()) {
                if ($body->eof()) {
                    $this->logger->debug('Reflag flag updates stream closed; reconnecting');

                    return;
                }

                $chunk = self::readChunk($body);
                $this->tick();
                if ($chunk === '') {
                    if (microtime(true) - $lastActivity > self::INACTIVITY_TIMEOUT) {
                        $this->logger->debug('Reflag flag updates stream stalled; reconnecting');

                        return;
                    }

                    continue;
                }

                $lastActivity = microtime(true);
                $buffer .= $chunk;
                while (preg_match('/\r\n|\r|\n/', $buffer, $match, PREG_OFFSET_CAPTURE) === 1) {
                    // A trailing \r may be the first half of \r\n; wait for more input.
                    if ($match[0][0] === "\r" && $match[0][1] === strlen($buffer) - 1) {
                        break;
                    }

                    $line = substr($buffer, 0, $match[0][1]);
                    $buffer = substr($buffer, $match[0][1] + strlen($match[0][0]));
                    if ($line === '') {
                        if ($data !== []) {
                            $this->dispatch($event, implode("\n", $data), $onEvent);
                        }

                        $event = 'message';
                        $data = [];
                        continue;
                    }

                    if ($line[0] === ':') {
                        continue;
                    }

                    [$field, $value] = str_contains($line, ':') ? explode(':', $line, 2) : [$line, ''];
                    if (str_starts_with($value, ' ')) {
                        $value = substr($value, 1);
                    }

                    if ($field === 'event') {
                        $event = $value;
                    } elseif ($field === 'data') {
                        $data[] = $value;
                    }
                }
            }
        } catch (Throwable $error) {
            // Proxies and load balancers routinely end long-lived streams; like the .NET SDK, this is not a warning.
            $this->logger->debug('Reflag flag updates stream failed; reconnecting: {error}: {message}', ['error' => $error::class, 'message' => $error->getMessage()]);
        } finally {
            $body->close();
        }
    }

    /**
     * Reads what is available. A read that hits the read timeout is an idle tick, not a failure:
     * over TLS, PHP stream reads fail (and Guzzle throws) instead of returning an empty string.
     */
    private static function readChunk(StreamInterface $body): string
    {
        try {
            return $body->read(8192);
        } catch (\RuntimeException $error) {
            if ($body->getMetadata('timed_out') === true && !$body->eof()) {
                return '';
            }

            throw $error;
        }
    }

    private function dispatch(string $event, string $payload, ?Closure $onEvent): void
    {
        $version = self::flagStateVersion($event, $payload);
        if ($version === null) {
            if ($event === 'message' && self::isMalformed($payload)) {
                // Never log the payload itself.
                $this->logger->warning('Failed to parse Reflag flag updates message');
            }

            return;
        }

        $this->client->refreshFlags($version);
        $onEvent?->__invoke('updated', ['flagStateVersion' => $version]);
    }

    private static function isMalformed(string $payload): bool
    {
        try {
            $message = Json::decode($payload);
            if (is_object($message) && ($message->name ?? null) === 'flags-updated' && is_string($message->data ?? null)) {
                Json::decode($message->data);
            }

            return !is_object($message);
        } catch (Throwable) {
            return true;
        }
    }

    /** Extracts the version from a `flags-updated` message, or null for anything else. */
    public static function flagStateVersion(string $event, string $payload): ?int
    {
        if ($event !== 'message') {
            return null;
        }

        try {
            $message = Json::decode($payload);
            if (!is_object($message) || ($message->name ?? null) !== 'flags-updated') {
                return null;
            }

            $data = $message->data ?? null;
            if (is_string($data)) {
                $data = Json::decode($data);
            }

            $version = is_object($data) ? ($data->flagStateVersion ?? null) : null;
            if (is_string($version) && preg_match('/^\d+$/', $version) === 1) {
                $version = (int) $version;
            }

            return is_int($version) && $version >= 0 ? $version : null;
        } catch (Throwable) {
            return null;
        }
    }

    /** Periodic work while connected or waiting: drain buffered telemetry. */
    private function tick(): void
    {
        if (!$this->drainTelemetry) {
            return;
        }

        $now = microtime(true);
        if ($now - $this->lastDrain < $this->client->options()->flushInterval) {
            return;
        }

        $this->lastDrain = $now;
        try {
            $this->client->drainTelemetry();
        } catch (Throwable $error) {
            $this->logger->warning('Reflag telemetry drain failed: {error}', ['error' => $error::class]);
        }
    }
}
