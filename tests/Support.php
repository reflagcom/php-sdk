<?php

declare(strict_types=1);

namespace Reflag\Tests;

use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Psr\Clock\ClockInterface;
use Psr\Log\AbstractLogger;

final class FrozenClock implements ClockInterface
{
    private DateTimeImmutable $now;

    public function __construct(string $now = '2026-12-01T12:00:00Z')
    {
        $this->now = new DateTimeImmutable($now, new DateTimeZone('UTC'));
    }

    public function now(): DateTimeImmutable
    {
        return $this->now;
    }

    public function advance(float $seconds): void
    {
        $this->now = $this->now->modify(sprintf('+%d microseconds', (int) round($seconds * 1000000)));
    }
}

final class MemoryLogger extends AbstractLogger
{
    /** @var list<array{string, string, array}> */
    public array $records = [];

    public function log($level, \Stringable|string $message, array $context = []): void
    {
        $this->records[] = [(string) $level, (string) $message, $context];
    }

    public function messages(): array
    {
        return array_map(static fn ($record) => $record[1], $this->records);
    }
}

/**
 * A scripted HTTP backend recording every request. Responses are queued per path: `/flags`
 * responses must be scripted; `/bulk` accepts by default unless a response is queued.
 */
final class FakeReflag
{
    /** @var array<string, list<Response|\Throwable>> */
    public array $queues = ['/flags' => [], '/bulk' => [], '/sse/server' => []];

    /** @var list<array{request: \Psr\Http\Message\RequestInterface}> */
    public array $history = [];

    public Client $client;

    public function __construct()
    {
        $handler = function (\Psr\Http\Message\RequestInterface $request) {
            $path = $request->getUri()->getPath();
            $next = array_shift($this->queues[$path]);
            if ($next === null) {
                if ($path === '/bulk') {
                    return \GuzzleHttp\Promise\Create::promiseFor(new Response(200, [], '{"success":true}'));
                }

                throw new \OutOfBoundsException("No scripted response for {$path}");
            }

            return $next instanceof \Throwable
                ? \GuzzleHttp\Promise\Create::rejectionFor($next)
                : \GuzzleHttp\Promise\Create::promiseFor($next);
        };
        $stack = HandlerStack::create($handler);
        $stack->push(Middleware::history($this->history));
        $this->client = new Client(['handler' => $stack, 'http_errors' => false]);
    }

    public function flags(array $flags, int $version = 1, ?string $etag = null, array $segments = []): self
    {
        $headers = ['Content-Type' => 'application/json'];
        if ($etag !== null) {
            $headers['ETag'] = $etag;
        }

        $this->queues['/flags'][] = new Response(200, $headers, json_encode([
            'success' => true,
            'protocolVersion' => 2,
            'flagStateVersion' => $version,
            'flags' => $flags,
            'segments' => $segments,
        ], JSON_PRESERVE_ZERO_FRACTION));

        return $this;
    }

    public function respond(int $status, string $body = '', array $headers = []): self
    {
        $this->queues['/flags'][] = new Response($status, $headers, $body);

        return $this;
    }

    public function bulk(int $status): self
    {
        $this->queues['/bulk'][] = new Response($status, [], $status < 300 ? '{"success":true}' : '');

        return $this;
    }

    /** Kept for readability in tests; /bulk accepts by default. */
    public function accepted(int $times = 1): self
    {
        return $this;
    }

    public function networkError(string $path = '/flags'): self
    {
        $this->queues[$path][] = new \GuzzleHttp\Exception\ConnectException('down', new \GuzzleHttp\Psr7\Request('GET', $path));

        return $this;
    }

    /** @return list<\Psr\Http\Message\RequestInterface> */
    public function requests(?string $path = null): array
    {
        $requests = array_map(static fn ($entry) => $entry['request'], $this->history);
        if ($path === null) {
            return $requests;
        }

        return array_values(array_filter($requests, static fn ($request) => $request->getUri()->getPath() === $path));
    }

    /** @return list<array> Events posted to /bulk (including failed posts). */
    public function events(): array
    {
        $events = [];
        foreach ($this->requests('/bulk') as $request) {
            array_push($events, ...json_decode((string) $request->getBody(), true));
        }

        return $events;
    }
}

final class Flags
{
    /** A Boolean flag that is on for the given company IDs (or everyone when null). */
    public static function boolean(string $key, ?array $companyIds = null, bool $secret = true, string $version = 'v1'): array
    {
        $rules = [];
        if ($companyIds !== null) {
            $rules[] = [
                'id' => 'rule-companies',
                'filter' => ['type' => 'context', 'field' => 'company.id', 'operator' => 'ANY_OF', 'values' => $companyIds],
                'result' => ['type' => 'variant', 'variantKey' => 'on'],
            ];
        }

        $rules[] = [
            'id' => 'default',
            'filter' => ['type' => 'constant', 'value' => true],
            'result' => ['type' => 'variant', 'variantKey' => $companyIds === null ? 'on' : 'off'],
        ];

        $flag = ['key' => $key, 'sourceVersionId' => "{$key}-{$version}", 'variants' => ['on' => true, 'off' => false], 'rules' => $rules];
        if (!$secret) {
            $flag['secret'] = false;
        }

        return $flag;
    }

    /** A multivariate flag with a single fixed variant. */
    public static function value(string $key, mixed $value, string $variant = 'only', bool $secret = true): array
    {
        $flag = [
            'key' => $key,
            'sourceVersionId' => "{$key}-v1",
            'variants' => [$variant => $value],
            'rules' => [[
                'id' => 'default',
                'filter' => ['type' => 'constant', 'value' => true],
                'result' => ['type' => 'variant', 'variantKey' => $variant],
            ]],
        ];
        if (!$secret) {
            $flag['secret'] = false;
        }

        return $flag;
    }
}
