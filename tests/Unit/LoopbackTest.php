<?php

declare(strict_types=1);

namespace Reflag\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Reflag\FlagUpdatesListener;
use Reflag\Internal\Definitions;
use Reflag\ReflagClient;
use Reflag\ReflagOptions;
use Reflag\Store\InMemoryStore;
use Reflag\TelemetryDriver;

/** Real HTTP against a loopback server: default Guzzle transport, ETags and SSE streaming. */
final class LoopbackTest extends TestCase
{
    /** @var resource|null */
    private static $server = null;

    private static string $state;

    private static int $port;

    public static function setUpBeforeClass(): void
    {
        self::$state = sys_get_temp_dir() . '/reflag-loopback-' . bin2hex(random_bytes(4));
        mkdir(self::$state);
        self::$port = random_int(20000, 40000);
        self::$server = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . self::$port, __DIR__ . '/../Fixtures/loopback-server.php'],
            [['pipe', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']],
            $pipes,
            null,
            ['REFLAG_TEST_STATE' => self::$state, 'PHP_CLI_SERVER_WORKERS' => '4'],
        );
        for ($i = 0; $i < 50; $i++) {
            if (@fsockopen('127.0.0.1', self::$port)) {
                return;
            }

            usleep(100000);
        }

        self::fail('Loopback server did not start');
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$server !== null) {
            // PHP < 8.3 leaves PHP_CLI_SERVER_WORKERS children running when the master stops.
            $master = proc_get_status(self::$server)['pid'];
            foreach (glob('/proc/[0-9]*/stat') ?: [] as $stat) {
                $fields = explode(' ', (string) @file_get_contents($stat));
                if (($fields[3] ?? null) === (string) $master) {
                    @posix_kill((int) $fields[0], SIGKILL) || @exec('kill -9 ' . (int) $fields[0]);
                }
            }

            proc_terminate(self::$server, SIGKILL);
            proc_close(self::$server);
        }

        array_map('unlink', glob(self::$state . '/*'));
        rmdir(self::$state);
    }

    protected function setUp(): void
    {
        Definitions::clearMemo();
        @unlink(self::$state . '/version');
        @unlink(self::$state . '/requests.log');
        @unlink(self::$state . '/bulk.log');
    }

    private function client(InMemoryStore $store, array $options = []): ReflagClient
    {
        return new ReflagClient(new ReflagOptions(...$options + [
            'secretKey' => 'sec_loopback',
            'apiBaseUrl' => 'http://127.0.0.1:' . self::$port,
            'store' => $store,
            'telemetryDriver' => TelemetryDriver::Request,
            'fetchTimeout' => 5.0,
        ]));
    }

    private function requests(string $path): array
    {
        $lines = @file(self::$state . '/requests.log', FILE_IGNORE_NEW_LINES) ?: [];

        return array_values(array_filter(array_map(static fn ($line) => json_decode($line, true), $lines), static fn ($r) => $r['path'] === $path));
    }

    public function testEtagRevalidationOverRealHttp(): void
    {
        $store = new InMemoryStore();
        $client = $this->client($store, ['refreshInterval' => 0.001, 'minRefreshInterval' => 0.0]);
        $this->assertFalse($client->getFlag('dash'));
        usleep(2000);
        $client->terminate();
        file_put_contents(self::$state . '/version', '2');
        usleep(2000);
        $client->terminate();

        $requests = $this->requests('/flags');
        $this->assertSame(['', '"v1"', '"v1"'], array_column($requests, 'ifNoneMatch'));
        Definitions::clearMemo();
        $this->assertTrue($this->client($store)->getFlag('dash'), 'the changed 200 replaced the snapshot');
    }

    public function testTelemetryIsPostedOverRealHttp(): void
    {
        $client = $this->client(new InMemoryStore());
        $client->updateUser('u1', ['n' => 1]);
        $client->flush();

        $posted = json_decode(trim(file_get_contents(self::$state . '/bulk.log')), true);
        $this->assertSame([['type' => 'user', 'userId' => 'u1', 'attributes' => ['n' => 1]]], $posted);
    }

    public function testPushUpdatesRefreshTheStore(): void
    {
        $store = new InMemoryStore();
        $client = $this->client($store);
        $this->assertFalse($client->getFlag('dash'));

        $updates = [];
        $client = $this->client($store, ['pushUrl' => 'http://127.0.0.1:' . self::$port . '/sse/server?channels=ignored']);
        (new FlagUpdatesListener($client, drainTelemetry: false))->run(
            static function () use (&$updates): bool {
                return $updates !== [];
            },
            10,
            static function (string $event, array $data) use (&$updates): void {
                if ($event === 'updated') {
                    $updates[] = $data['flagStateVersion'];
                }
            },
        );

        $this->assertSame([2], $updates, 'only flags-updated messages trigger refreshes');
        $flags = $this->requests('/flags');
        $this->assertSame('waitForVersion=2', end($flags)['query']);
        $this->assertSame('', end($flags)['ifNoneMatch'], 'target-version refreshes are unconditional');
        $this->assertSame('Bearer sec_loopback', $this->requests('/sse/server')[0]['auth']);
        $this->assertSame(2, $client->flagStateVersion());
        Definitions::clearMemo();
        $this->assertTrue($this->client($store)->getFlag('dash'));
    }

    public function testMessageParsing(): void
    {
        $this->assertSame(3, FlagUpdatesListener::flagStateVersion('message', '{"name":"flags-updated","data":{"flagStateVersion":3}}'));
        $this->assertSame(4, FlagUpdatesListener::flagStateVersion('message', '{"name":"flags-updated","data":"{\"flagStateVersion\":\"4\"}"}'));
        $this->assertNull(FlagUpdatesListener::flagStateVersion('ping', '{"name":"flags-updated","data":{"flagStateVersion":3}}'));
        $this->assertNull(FlagUpdatesListener::flagStateVersion('message', '{"name":"flags-updated","data":{"flagStateVersion":-1}}'));
        $this->assertNull(FlagUpdatesListener::flagStateVersion('message', 'not json'));
    }
}
