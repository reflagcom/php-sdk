<?php

declare(strict_types=1);

namespace Reflag\Tests\Unit;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Reflag\ClientStatus;
use Reflag\Contracts\ProvidesReflagContext;
use Reflag\Internal\Definitions;
use Reflag\ReflagClient;
use Reflag\ReflagContext;
use Reflag\ReflagOptions;
use Reflag\Store\InMemoryStore;
use Reflag\TelemetryDriver;
use Reflag\Tests\FakeReflag;
use Reflag\Tests\Flags;
use Reflag\Tests\FrozenClock;
use Reflag\Tests\MemoryLogger;
use TypeError;

final class ClientTest extends TestCase
{
    private FakeReflag $reflag;

    private FrozenClock $clock;

    private MemoryLogger $logger;

    protected function setUp(): void
    {
        Definitions::clearMemo();
        $this->reflag = new FakeReflag();
        $this->clock = new FrozenClock();
        $this->logger = new MemoryLogger();
    }

    private function client(array $options = []): ReflagClient
    {
        return new ReflagClient(new ReflagOptions(...$options + [
            'secretKey' => 'sec_test',
            'httpClient' => $this->reflag->client,
            'clock' => $this->clock,
            'logger' => $this->logger,
            'telemetryDriver' => TelemetryDriver::Request,
        ]));
    }

    public function testRequiresSecretKeyUnlessOffline(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new ReflagClient(new ReflagOptions());
    }

    public function testOfflineReadsUseDefaultsAndOverrides(): void
    {
        $client = new ReflagClient(new ReflagOptions(offline: true, flagOverrides: ['beta' => true, 'theme' => 'dark']));

        $this->assertTrue($client->getFlag('beta'));
        $this->assertFalse($client->getFlag('missing'));
        $this->assertSame('dark', $client->getFlag('theme', 'light'));
        $this->assertSame(10, $client->getFlag('limit', 10));
        $this->assertSame(ClientStatus::Offline, $client->status());
        $this->assertSame(['beta' => true, 'theme' => 'dark'], $client->getFlags());
    }

    public function testEvaluatesLocallyAfterOneFetch(): void
    {
        $this->reflag->flags([Flags::boolean('dash', ['acme']), Flags::value('model', ['name' => 'large', 'max' => 2000])])->accepted();
        $client = $this->client();

        $this->assertTrue($client->getFlag('dash', false, ['company' => ['id' => 'acme']]));
        $this->assertFalse($client->getFlag('dash', false, ['company' => ['id' => 'other']]));
        $this->assertSame(['name' => 'large', 'max' => 2000], $client->getFlag('model', null));
        $this->assertSame(['name' => 'large', 'max' => 2000], $client->getFlag('model', ['name' => 'small']));
        $this->assertSame(ClientStatus::Ready, $client->status());
        $this->assertSame(1, $client->flagStateVersion());
        $this->assertCount(1, $this->reflag->requests('/flags'));
        $this->assertSame('Bearer sec_test', $this->reflag->requests('/flags')[0]->getHeaderLine('Authorization'));
        $this->assertStringStartsWith('php-sdk/', $this->reflag->requests('/flags')[0]->getHeaderLine('reflag-sdk-version'));
    }

    public function testCategoryMismatchReturnsDefault(): void
    {
        $this->reflag->flags([Flags::value('theme', 'dark'), Flags::value('count', 0), Flags::value('nothing', null), Flags::value('obj', new \stdClass())]);
        $client = $this->client(['offline' => false]);

        $this->assertFalse($client->getFlag('theme'));
        $this->assertSame(5, $client->getFlag('theme', 5));
        $this->assertSame('dark', $client->getFlag('theme', 'light'));
        $this->assertSame(0, $client->getFlag('count', 10), 'falsy values are preserved');
        $this->assertSame(0, $client->getFlag('count', 1.5), 'int and float share the number category');
        $this->assertNull($client->getFlag('nothing', null), 'a null default accepts JSON null');
        $this->assertSame('fallback', $client->getFlag('nothing', 'fallback'));
        $this->assertSame([], $client->getFlag('obj', ['a' => 1]));
        $this->assertSame(['x'], $client->getFlag('obj', ['x']), 'objects do not satisfy list defaults');
        $this->assertContains('Reflag flag {flag} returned an unexpected JSON type; using the default', $this->logger->messages());
    }

    public function testBooleanReadNeverCoercesTruthiness(): void
    {
        $this->reflag->flags([Flags::value('one', 1), Flags::value('yes', 'true')]);
        $client = $this->client();

        $this->assertFalse($client->getFlag('one'));
        $this->assertFalse($client->getFlag('yes'));
    }

    public function testReturnedValuesAreDetached(): void
    {
        $this->reflag->flags([Flags::value('cfg', ['list' => [1, 2]])]);
        $client = $this->client();
        $value = $client->getFlag('cfg', null);
        $value['list'][] = 3;

        $this->assertSame(['list' => [1, 2]], $client->getFlag('cfg', null));
    }

    public function testCheckEventsCarryVariantIdentityNotPayload(): void
    {
        $this->reflag->flags([Flags::value('model', ['name' => 'large'], 'large-model')], 7)->accepted(2);
        $client = $this->client();
        $client->getFlag('model', null, ['user' => ['id' => 42, 'name' => 'Ada'], 'company' => ['id' => 'acme']]);
        $client->getFlag('missing', false, ['user' => ['id' => 42, 'name' => 'Ada']]);
        $client->flush();

        $events = $this->reflag->events();
        $checks = array_values(array_filter($events, static fn ($e) => $e['type'] === 'feature-flag-event'));
        $this->assertCount(2, $checks);
        $this->assertSame([
            'type' => 'feature-flag-event',
            'action' => 'check',
            'key' => 'model',
            'evalContext' => ['user' => ['id' => '42', 'name' => 'Ada'], 'company' => ['id' => 'acme']],
            'evalRuleResults' => [true],
            'flagStateVersion' => 7,
            'evalResult' => 'large-model',
            'sourceVersionId' => 'model-v1',
            'matchedRuleId' => 'default',
        ], $checks[0]);
        $this->assertArrayNotHasKey('evalResult', $checks[1], 'missing flags have no authored identity');

        $types = array_column($events, 'type');
        $this->assertContains('user', $types);
        $this->assertContains('company', $types);
        $company = $events[array_search('company', $types, true)];
        $this->assertSame(['type' => 'company', 'companyId' => 'acme', 'userId' => '42', 'attributes' => []], $company);
        $this->assertSame('{}', json_encode(json_decode((string) $this->reflag->requests('/bulk')[0]->getBody())[0]->attributes ?? new \stdClass()));
    }

    public function testDefaultsAndOverridesHaveNoAuthoredIdentity(): void
    {
        $this->reflag->flags([Flags::boolean('dash'), Flags::value('theme', 'dark')])->accepted();
        $client = $this->client(['flagOverrides' => ['dash' => false]]);
        $client->getFlag('dash', false, ['user' => ['id' => 'u']]);
        $client->getFlag('theme', 5, ['user' => ['id' => 'u']]);
        $client->flush();

        foreach (array_filter($this->reflag->events(), static fn ($e) => $e['type'] === 'feature-flag-event') as $check) {
            $this->assertArrayNotHasKey('evalResult', $check);
            $this->assertArrayNotHasKey('sourceVersionId', $check);
        }
    }

    public function testIdenticalChecksAreDeduplicated(): void
    {
        $this->reflag->flags([Flags::boolean('dash')])->accepted();
        $client = $this->client();
        for ($i = 0; $i < 5; $i++) {
            $client->getFlag('dash', false, ['user' => ['id' => 'u']]);
        }

        $client->getFlag('dash', false, ['user' => ['id' => 'other']]);
        $client->flush();

        $checks = array_filter($this->reflag->events(), static fn ($e) => $e['type'] === 'feature-flag-event');
        $this->assertCount(2, $checks);
        $this->assertCount(2, array_filter($this->reflag->events(), static fn ($e) => $e['type'] === 'user'));
    }

    public function testDisablingTelemetrySkipsChecksAndContextSync(): void
    {
        $this->reflag->flags([Flags::boolean('dash')]);
        $client = $this->client();
        $bound = $client->for(['user' => ['id' => 'u']], telemetry: false);
        $bound->getFlag('dash');
        $client->flush();

        $this->assertSame([], $this->reflag->requests('/bulk'));
    }

    public function testExplicitAttributeUpdatesAreSent(): void
    {
        $this->reflag->flags([])->accepted();
        $client = $this->client();
        $client->updateUser('u1', ['plan' => 'pro'], active: false);
        $client->updateCompany(7, ['tier' => 'gold'], userId: 'u1');
        $client->flush();

        $events = $this->reflag->events();
        $this->assertContains(['type' => 'user', 'userId' => 'u1', 'attributes' => ['plan' => 'pro'], 'context' => ['active' => false]], $events);
        $this->assertContains(['type' => 'company', 'companyId' => '7', 'userId' => 'u1', 'attributes' => ['tier' => 'gold']], $events);
    }

    public function testScopedOverridesWinAndAreRemoved(): void
    {
        $client = new ReflagClient(new ReflagOptions(offline: true, flagOverrides: ['a' => true]));
        $client->setFlagOverrides(fn (ReflagContext $context) => ['a' => $context->companyId() === 'qa']);

        $this->assertTrue($client->getFlag('a', false, ['company' => ['id' => 'qa']]));
        $result = $client->withFlagOverrides(['a' => 'scoped'], fn () => $client->getFlag('a', null, ['company' => ['id' => 'qa']]));
        $this->assertSame('scoped', $result);
        $this->assertTrue($client->getFlag('a', false, ['company' => ['id' => 'qa']]));

        try {
            $client->withFlagOverrides(['a' => false], fn () => throw new \RuntimeException('boom'));
        } catch (\RuntimeException) {
        }

        $this->assertTrue($client->getFlag('a', false, ['company' => ['id' => 'qa']]));
        $client->clearFlagOverrides();
        $this->assertFalse($client->getFlag('a', false, ['company' => ['id' => 'qa']]));
    }

    public function testEnvironmentOverrides(): void
    {
        $_ENV['REFLAG_FLAGS_ENABLED'] = 'one, two';
        $_ENV['REFLAG_FLAGS_DISABLED'] = 'three';
        try {
            $client = new ReflagClient(new ReflagOptions(offline: true, flagOverrides: ['two' => false]));
            $this->assertTrue($client->getFlag('one'));
            $this->assertFalse($client->getFlag('two'), 'explicit overrides win over the environment');
            $this->assertFalse($client->getFlag('three'));

            $client->setFlagOverrides(['four' => true]);
            $this->assertFalse($client->getFlag('one'), 'replacing the overrides replaces the environment ones too');
            $this->assertTrue($client->getFlag('four'));

            $fake = new \Reflag\Laravel\Testing\ReflagFake(['two' => true]);
            $this->assertFalse($fake->getFlag('one'), 'fakes ignore the environment');
            $this->assertTrue($fake->getFlag('two'));
        } finally {
            unset($_ENV['REFLAG_FLAGS_ENABLED'], $_ENV['REFLAG_FLAGS_DISABLED']);
        }
    }

    public function testBootstrapIncludesOnlyClientVisibleFlagsAndNoChecks(): void
    {
        $this->reflag->flags([Flags::boolean('public', null, false), Flags::boolean('server-only'), Flags::value('empty-object', new \stdClass(), 'v', false)], 3);
        $client = $this->client();
        $bootstrap = $client->getFlagsForBootstrap(['user' => ['id' => 'u1'], 'company' => ['id' => 'c1', 'plan' => 'pro']]);

        $this->assertSame(['public', 'empty-object'], array_keys($bootstrap->flags));
        $json = json_decode($bootstrap->toJson(), true);
        $this->assertSame(2, $json['protocolVersion']);
        $this->assertSame(3, $json['flagStateVersion']);
        $this->assertSame(['user' => ['id' => 'u1'], 'company' => ['id' => 'c1', 'plan' => 'pro']], $json['context']);
        $this->assertTrue($json['flags']['public']['resolved']);
        $this->assertStringContainsString('"value":{}', $bootstrap->toJson(), 'empty objects stay objects');

        $client->flush();
        $this->assertSame([], array_filter($this->reflag->events(), static fn ($e) => $e['type'] === 'feature-flag-event'));
    }

    public function testEmptyBootstrapSerializesObjects(): void
    {
        $client = new ReflagClient(new ReflagOptions(offline: true));
        $this->assertSame('{"protocolVersion":2,"context":{},"flags":{}}', $client->getFlagsForBootstrap()->toJson());
        $this->assertStringNotContainsString('<', $client->getFlagsForBootstrap(['other' => ['x' => '</script>']])->toHtmlSafeJson());
    }

    public function testContextValidation(): void
    {
        $client = new ReflagClient(new ReflagOptions(offline: true));
        $this->expectException(InvalidArgumentException::class);
        $client->getFlag('x', false, ['users' => ['id' => 'u']]);
    }

    public function testRejectsBooleanIdsAndUnsupportedObjects(): void
    {
        $client = new ReflagClient(new ReflagOptions(offline: true));
        try {
            $client->getFlag('x', false, ['user' => ['id' => true]]);
            $this->fail('boolean IDs must be rejected');
        } catch (InvalidArgumentException) {
        }

        $this->expectException(TypeError::class);
        $client->getFlag('x', false, new \DateTimeImmutable());
    }

    public function testProvidesReflagContextObjects(): void
    {
        $this->reflag->flags([Flags::boolean('dash', ['acme'])]);
        $client = $this->client();
        $user = new class implements ProvidesReflagContext {
            public function toReflagContext(): array
            {
                return ['user' => ['id' => 'u1'], 'company' => ['id' => 'acme']];
            }
        };

        $this->assertTrue($client->getFlag('dash', false, $user));
        $this->assertTrue($client->for($user)->getFlag('dash'));
        $this->assertFalse($client->for($user, ['id' => 'other'])->getFlag('dash'));
    }

    public function testArrayValuedContextTargeting(): void
    {
        $flag = Flags::boolean('admins');
        $flag['rules'] = [
            ['id' => 'r', 'filter' => ['type' => 'context', 'field' => 'user.roles', 'operator' => 'CONTAINS', 'values' => ['admin']], 'result' => ['type' => 'variant', 'variantKey' => 'on']],
            ['id' => 'd', 'filter' => ['type' => 'constant', 'value' => true], 'result' => ['type' => 'variant', 'variantKey' => 'off']],
        ];
        $this->reflag->flags([$flag]);
        $client = $this->client();

        $this->assertTrue($client->getFlag('admins', false, ['user' => ['id' => 'u', 'roles' => ['editor', 'admin']]]));
        $this->assertFalse($client->getFlag('admins', false, ['user' => ['id' => 'u', 'roles' => ['Admin']]]));
        $this->assertFalse($client->getFlag('admins', false, ['user' => ['id' => 'u', 'roles' => []]]));
    }

    public function testInvalidCollectionKeepsDefaultsAndLogsWithoutBody(): void
    {
        $this->reflag->respond(200, '{"success":true,"protocolVersion":2,"flagStateVersion":1,"flags":[{"key":"x","secret_payload":"zzz"}],"segments":[]}');
        $client = $this->client();

        $this->assertFalse($client->getFlag('x'));
        $this->assertSame(ClientStatus::Degraded, $client->status());
        foreach ($this->logger->records as [$level, $message, $context]) {
            $this->assertStringNotContainsString('zzz', $message . json_encode($context));
        }
    }

    public function testUnsupportedProtocolIsRejected(): void
    {
        $this->reflag->respond(200, '{"success":true,"protocolVersion":1,"flags":[]}');
        $client = $this->client();
        $this->assertFalse($client->getFlag('x'));
        $this->assertSame(ClientStatus::Degraded, $client->status());
    }

    public function testEmptyCollectionIsReady(): void
    {
        $this->reflag->flags([]);
        $client = $this->client();
        $this->assertFalse($client->getFlag('x'));
        $this->assertSame(ClientStatus::Ready, $client->status());
    }

    public function testGetFlagDefinitionsIsNative(): void
    {
        $this->reflag->flags([Flags::value('cfg', ['a' => 1])], 2, null, [['key' => 'seg', 'filter' => ['type' => 'constant', 'value' => true]]]);
        $definitions = $this->client()->getFlagDefinitions();

        $this->assertSame('cfg', $definitions['flags'][0]['key']);
        $this->assertSame(['only' => ['a' => 1]], $definitions['flags'][0]['variants']);
        $this->assertSame('seg', $definitions['segments'][0]['key']);
    }

    public function testSharedStoreServesOtherClientsWithoutFetching(): void
    {
        $store = new InMemoryStore($this->clock);
        $this->reflag->flags([Flags::boolean('dash')]);
        $this->assertTrue($this->client(['store' => $store])->getFlag('dash'));
        Definitions::clearMemo();

        $this->assertTrue($this->client(['store' => $store])->getFlag('dash'));
        $this->assertCount(1, $this->reflag->requests('/flags'));
    }
}
