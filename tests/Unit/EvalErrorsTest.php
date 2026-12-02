<?php

declare(strict_types=1);

namespace Reflag\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Reflag\Internal\Definitions;
use Reflag\ReflagClient;
use Reflag\ReflagOptions;
use Reflag\TelemetryDriver;
use Reflag\Tests\FakeReflag;
use Reflag\Tests\Flags;
use Reflag\Tests\FrozenClock;
use Reflag\Tests\MemoryLogger;

/**
 * Evaluation diagnostics reach Reflag: each check event carries the flag's errors as
 * `evalErrors`, in the shape the .NET, Node and Python SDKs send. INVALID_FLAG_DEFINITION is
 * covered by the parity vectors: like those SDKs, wire validation rejects such definitions first.
 */
final class EvalErrorsTest extends TestCase
{
    private FakeReflag $reflag;

    private MemoryLogger $logger;

    protected function setUp(): void
    {
        Definitions::clearMemo();
        $this->logger = new MemoryLogger();
        $this->reflag = (new FakeReflag())->flags([
            self::flag('gated', ['type' => 'context', 'field' => 'company.plan', 'operator' => 'ANY_OF', 'values' => ['enterprise']]),
            self::flag('dependent', ['type' => 'flag', 'key' => 'gated', 'variantKey' => 'on']),
            self::flag('tags', ['type' => 'context', 'field' => 'user.tags', 'operator' => 'GT', 'values' => ['1']]),
            self::flag('credits', ['type' => 'context', 'field' => 'company.credits', 'operator' => 'GT', 'values' => ['lots']]),
            Flags::boolean('clean'),
        ], version: 7);
    }

    private static function flag(string $key, array $filter): array
    {
        return [
            'key' => $key,
            'sourceVersionId' => "{$key}-v1",
            'variants' => ['on' => true, 'off' => false],
            'rules' => [
                ['id' => 'rule-0', 'filter' => $filter, 'result' => ['type' => 'variant', 'variantKey' => 'on']],
                ['id' => 'default', 'filter' => ['type' => 'constant', 'value' => true], 'result' => ['type' => 'variant', 'variantKey' => 'off']],
            ],
        ];
    }

    private function client(): ReflagClient
    {
        return new ReflagClient(new ReflagOptions(
            secretKey: 'sec_test',
            httpClient: $this->reflag->client,
            clock: new FrozenClock(),
            logger: $this->logger,
            telemetryDriver: TelemetryDriver::Request,
        ));
    }

    /** @return array<string, array> Check events by flag key. */
    private function checks(): array
    {
        $checks = [];
        foreach ($this->reflag->events() as $event) {
            if (($event['type'] ?? null) === 'feature-flag-event') {
                $checks[$event['key']] = $event;
            }
        }

        return $checks;
    }

    public function testEvaluationErrorsAreSentWithEachCheck(): void
    {
        $client = $this->client();
        $context = ['user' => ['id' => 'u1', 'tags' => ['a', 'b']], 'company' => ['id' => 'c1', 'credits' => 5]];
        foreach (['gated', 'dependent', 'tags', 'credits', 'clean'] as $key) {
            $client->getFlag($key, context: $context);
        }
        $client->flush();

        $checks = $this->checks();
        $missing = ['code' => 'MISSING_CONTEXT_FIELD', 'field' => 'company.plan', 'message' => 'Context field "company.plan" is required to evaluate targeting rules.'];

        $this->assertSame([$missing], $checks['gated']['evalErrors']);
        $this->assertSame('off', $checks['gated']['evalResult'], 'a missing field still resolves through the default rule');
        $this->assertSame([false, true], $checks['gated']['evalRuleResults']);
        $this->assertSame(7, $checks['gated']['flagStateVersion']);

        $this->assertSame([$missing + ['source' => ['type' => 'flag', 'key' => 'gated']]], $checks['dependent']['evalErrors'], 'propagated through the flag reference');

        $this->assertSame([[
            'code' => 'UNSUPPORTED_ARRAY_OPERATOR',
            'field' => 'user.tags',
            'operator' => 'GT',
            'message' => 'Operator GT does not support array-valued context field "user.tags".',
        ]], $checks['tags']['evalErrors']);

        $this->assertSame([[
            'code' => 'INVALID_COMPARISON',
            'field' => 'company.credits',
            'operator' => 'GT',
            'message' => 'Operator GT requires valid comparison values for context field "company.credits".',
        ]], $checks['credits']['evalErrors']);

        $this->assertArrayNotHasKey('evalErrors', $checks['clean'], 'no empty evalErrors list');

        // Context values never appear in diagnostics.
        $wire = json_encode(array_map(static fn (array $check) => $check['evalErrors'] ?? [], $checks));
        $this->assertStringNotContainsString('"a"', $wire);
        $this->assertStringNotContainsString('lots', $wire);
        $this->assertStringNotContainsString('enterprise', $wire);
    }

    public function testErrorsSurviveATypeMismatchAndAreLogged(): void
    {
        $client = $this->client();
        $this->assertSame('fallback', $client->getFlag('gated', 'fallback', ['company' => ['id' => 'c1']]));
        $client->flush();

        $check = $this->checks()['gated'];
        $this->assertSame('MISSING_CONTEXT_FIELD', $check['evalErrors'][0]['code']);
        $this->assertArrayNotHasKey('evalResult', $check, 'the default was used, so no variant was selected');
        $this->assertContains(['warning', 'Reflag flag {flag} could not evaluate some targeting rules: {codes}', ['flag' => 'gated', 'codes' => 'MISSING_CONTEXT_FIELD']], $this->logger->records);
    }

    public function testTheSameErrorIsDedupedButADifferentErrorIsNot(): void
    {
        $client = $this->client();
        $client->getFlag('gated', context: ['company' => ['id' => 'c1']]);
        $client->getFlag('gated', context: ['company' => ['id' => 'c1']]);
        $client->getFlag('gated', context: ['company' => ['id' => 'c1', 'plan' => 'free']]);
        $client->flush();

        $checks = array_values(array_filter($this->reflag->events(), static fn ($e) => ($e['key'] ?? null) === 'gated'));
        $this->assertCount(2, $checks);
        $this->assertArrayHasKey('evalErrors', $checks[0]);
        $this->assertArrayNotHasKey('evalErrors', $checks[1]);
    }
}
