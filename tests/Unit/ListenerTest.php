<?php

declare(strict_types=1);

namespace Reflag\Tests\Unit;

use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\StreamDecoratorTrait;
use GuzzleHttp\Psr7\Utils;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\StreamInterface;
use Reflag\FlagUpdatesListener;
use Reflag\Internal\Definitions;
use Reflag\ReflagClient;
use Reflag\ReflagOptions;
use Reflag\Store\InMemoryStore;
use Reflag\Tests\FakeReflag;
use Reflag\Tests\Flags;
use Reflag\Tests\MemoryLogger;

final class ListenerTest extends TestCase
{
    /**
     * Over TLS, a read that hits read_timeout makes Guzzle throw "Unable to read from stream"
     * with timed_out metadata (verified against the live endpoint). That is an idle tick.
     */
    public function testReadTimeoutsOnTlsStreamsAreIdleTicksNotFailures(): void
    {
        Definitions::clearMemo();
        $reflag = new FakeReflag();
        $reflag->flags([Flags::boolean('dash', ['nobody'])], 1)->flags([Flags::boolean('dash')], 2);
        $logger = new MemoryLogger();
        $client = new ReflagClient(new ReflagOptions(secretKey: 'sec_test', store: new InMemoryStore(), httpClient: $reflag->client, logger: $logger));

        $stream = new ScriptedStream(["", "", ": ping\n\n", "", "data: {\"name\":\"flags-updated\",\"data\":{\"flagStateVersion\":2}}\n\n"]);
        $reflag->queues['/sse/server'][] = new Response(200, ['Content-Type' => 'text/event-stream'], $stream);

        $updates = [];
        (new FlagUpdatesListener($client, $reflag->client, drainTelemetry: false, sleep: static fn () => null))->run(
            static function () use (&$updates): bool {
                return $updates !== [];
            },
            5,
            static function (string $event, array $data) use (&$updates): void {
                if ($event === 'updated') {
                    $updates[] = $data['flagStateVersion'];
                }
            },
        );

        $this->assertSame([2], $updates);
        $this->assertSame(2, $client->flagStateVersion());
        $this->assertSame([], array_values(array_filter($logger->messages(), static fn (string $m): bool => str_contains($m, 'stream failed'))));
        $this->assertContains(['debug', 'Reflag flags updated to version {version}', ['version' => 2]], $logger->records);
    }

    /** Like Node and .NET: the push URL defaults to Reflag's, not apiBaseUrl, and drops `channels`. */
    public function testPushUrl(): void
    {
        Definitions::clearMemo();
        $reflag = new FakeReflag();
        $reflag->flags([Flags::boolean('dash')]);
        $client = new ReflagClient(new ReflagOptions(secretKey: 'sec_test', apiBaseUrl: 'https://eu.example.test', store: new InMemoryStore(), httpClient: $reflag->client));
        $reflag->queues['/sse/server'][] = new Response(503, [], '');
        (new FlagUpdatesListener($client, $reflag->client, drainTelemetry: false))->connectAndRead(static fn (): bool => true);
        $this->assertSame(ReflagOptions::DEFAULT_PUSH_URL, (string) $reflag->requests('/sse/server')[0]->getUri());

        $this->assertSame('https://push.test/sse/server', FlagUpdatesListener::pushUrl('https://push.test/sse/server?channels=a,b'));
        $this->assertSame('https://push.test/sse/server?x=1&y=2', FlagUpdatesListener::pushUrl('https://push.test/sse/server?x=1&Channels=a&y=2'));
        $this->assertSame('https://push.test/sse/server', FlagUpdatesListener::pushUrl('https://push.test/sse/server'));
    }

    /** Log levels follow the .NET SDK: only connect failures, bad responses and bad messages warn. */
    public function testLogLevelsMatchTheDotnetSdk(): void
    {
        Definitions::clearMemo();
        $reflag = new FakeReflag();
        $reflag->flags([Flags::boolean('dash')])->flags([Flags::boolean('dash')])->flags([Flags::boolean('dash')]);
        $logger = new MemoryLogger();
        $client = new ReflagClient(new ReflagOptions(secretKey: 'sec_test', store: new InMemoryStore(), httpClient: $reflag->client, logger: $logger));

        // 1: connects, gets a malformed message and an unrelated one, then the server closes the stream.
        $reflag->queues['/sse/server'][] = new Response(200, [], new ScriptedStream(["data: not json\n\n", "data: {\"name\":\"other\"}\n\n"], eofWhenDone: true));
        // 2: the stream drops mid-read.
        $reflag->queues['/sse/server'][] = new Response(200, [], new ScriptedStream(["", "BROKEN"]));
        // 3: an invalid response, 4: a connection failure.
        $reflag->queues['/sse/server'][] = new Response(503, [], '');
        $reflag->networkError('/sse/server');

        $disconnects = 0;
        (new FlagUpdatesListener($client, $reflag->client, drainTelemetry: false, sleep: static fn () => null, initialReconnectDelay: 0.01, maxReconnectDelay: 0.02))->run(
            static function () use (&$disconnects): bool {
                return $disconnects >= 4;
            },
            30,
            static function (string $event) use (&$disconnects): void {
                $disconnects += $event === 'disconnected' ? 1 : 0;
            },
        );

        $listener = array_values(array_filter($logger->records, static fn (array $r): bool => str_contains($r[1], 'flag updates')));
        $this->assertSame([
            ['debug', 'Reflag flag updates connection established'],
            ['warning', 'Failed to parse Reflag flag updates message'],
            ['debug', 'Reflag flag updates stream closed; reconnecting'],
            ['debug', 'Reflag flag updates connection established'],
            ['debug', 'Reflag flag updates stream failed; reconnecting: {error}: {message}'],
            ['warning', 'Reflag flag updates returned an invalid response: {status} {reason}'],
            ['warning', 'Failed to connect to Reflag flag updates: {error}: {message}'],
        ], array_map(static fn (array $r): array => [$r[0], $r[1]], $listener));
        $this->assertSame(['status' => 503, 'reason' => 'Service Unavailable'], $listener[5][2]);
        // PSR-3: exceptions go in the 'exception' context key so Monolog, Sentry and Flare keep the trace.
        $this->assertInstanceOf(\RuntimeException::class, $listener[4][2]['exception']);
        $this->assertInstanceOf(\Throwable::class, $listener[6][2]['exception']);
        $this->assertStringNotContainsString('not json', json_encode($logger->records), 'payloads are never logged');

        // Like the .NET SDK's HandleReconnect: every successful (re)connection refetches flags, so
        // updates published while disconnected are not missed. Failed attempts do not.
        $this->assertSame(
            ['/sse/server', '/flags', '/sse/server', '/flags', '/sse/server', '/sse/server'],
            array_map(static fn ($request): string => $request->getUri()->getPath(), $reflag->requests()),
        );
    }
}

/** A stream that replays reads: "" simulates a TLS read timeout, "BROKEN" a dropped connection. */
final class ScriptedStream implements StreamInterface
{
    use StreamDecoratorTrait;

    private StreamInterface $stream;

    private bool $timedOut = false;

    /** @param list<string> $script */
    public function __construct(private array $script, private readonly bool $eofWhenDone = false)
    {
        $this->stream = Utils::streamFor('');
    }

    public function read($length): string
    {
        $next = array_shift($this->script);
        if ($next === '') {
            $this->timedOut = true;
            throw new \RuntimeException('Unable to read from stream');
        }

        if ($next === 'BROKEN') {
            $this->timedOut = false;
            throw new \RuntimeException('Connection reset by peer');
        }

        return $next ?? '';
    }

    public function eof(): bool
    {
        return $this->eofWhenDone && $this->script === [];
    }

    public function getMetadata($key = null)
    {
        return $key === 'timed_out' ? $this->timedOut : null;
    }
}
