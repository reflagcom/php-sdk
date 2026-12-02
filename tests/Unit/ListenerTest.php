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

        $stream = new class (["", "", ": ping\n\n", "", "data: {\"name\":\"flags-updated\",\"data\":{\"flagStateVersion\":2}}\n\n"]) implements StreamInterface {
            use StreamDecoratorTrait;

            private StreamInterface $stream;

            private bool $timedOut = false;

            /** @param list<string> $script "" simulates a timed-out read */
            public function __construct(private array $script)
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

                return $next ?? '';
            }

            public function eof(): bool
            {
                return false;
            }

            public function getMetadata($key = null)
            {
                return $key === 'timed_out' ? $this->timedOut : null;
            }
        };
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
    }
}
