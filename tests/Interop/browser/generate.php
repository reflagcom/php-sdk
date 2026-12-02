<?php
// Generates bootstrap payloads with the PHP SDK, plus the values PHP itself reads, for check.mjs.
// Usage: php generate.php <output.json>. With REFLAG_INTEROP_SECRET_KEY set, also bootstraps a live environment.
require __DIR__ . '/../../../vendor/autoload.php';

use Reflag\Fallback\ReflagFallbackProviders;
use Reflag\Internal\Definitions;
use Reflag\ReflagClient;
use Reflag\ReflagOptions;
use Reflag\Store\InMemoryStore;
use Reflag\Tests\FakeReflag;

function constant_rule(string $variant): array { return ['id' => 'default', 'filter' => ['type' => 'constant', 'value' => true], 'result' => ['type' => 'variant', 'variantKey' => $variant]]; }
function flag(string $key, array $variants, array $rules, bool $secret = false): array {
    return ['key' => $key, 'sourceVersionId' => "$key-v1", 'variants' => (object) $variants, 'rules' => $rules, 'secret' => $secret];
}
$definitions = [
    flag('bool-on', ['on' => true, 'off' => false], [constant_rule('on')]),
    flag('bool-off', ['on' => true, 'off' => false], [constant_rule('off')]),
    flag('string', ['dark' => 'dark', 'light' => 'light'], [constant_rule('dark')]),
    flag('integer', ['n' => 42], [constant_rule('n')]),
    flag('float', ['n' => 1.5], [constant_rule('n')]),
    flag('zero-float', ['n' => 2.0], [constant_rule('n')]),
    flag('object', ['cfg' => (object) ['model' => 'large', 'limits' => (object) ['tokens' => 1000], 'tags' => ['a', 'b']]], [constant_rule('cfg')]),
    flag('empty-object', ['e' => new stdClass()], [constant_rule('e')]),
    flag('empty-list', ['e' => []], [constant_rule('e')]),
    flag('null-value', ['n' => null], [constant_rule('n')]),
    flag('unicode', ['u' => "Ærøskøbing </script> \u{1F680}"], [constant_rule('u')]),
    // A rule on a field the context lacks -> MISSING_CONTEXT_FIELD error, falls through to default.
    flag('needs-email', ['yes' => true, 'no' => false], [
        ['id' => 'by-email', 'filter' => ['type' => 'context', 'field' => 'user.email', 'operator' => 'IS', 'values' => ['ada@example.com']], 'result' => ['type' => 'variant', 'variantKey' => 'yes']],
        constant_rule('no'),
    ]),
    // Segment reference (errors from segments carry a source, which bootstrap strips).
    flag('pro-segment', ['yes' => true, 'no' => false], [
        ['id' => 'pro', 'filter' => ['type' => 'segment', 'key' => 'pro-companies'], 'result' => ['type' => 'variant', 'variantKey' => 'yes']],
        constant_rule('no'),
    ]),
    // Flag dependency.
    flag('depends-on-bool-on', ['yes' => true, 'no' => false], [
        ['id' => 'dep', 'filter' => ['type' => 'flag', 'key' => 'bool-on', 'variantKey' => 'on'], 'result' => ['type' => 'variant', 'variantKey' => 'yes']],
        constant_rule('no'),
    ]),
    // Percentage distribution (allocationIndex in ruleResults).
    flag('split', ['a' => 'A', 'b' => 'B'], [
        ['id' => 'rollout', 'filter' => ['type' => 'constant', 'value' => true], 'result' => ['type' => 'percentageDistribution', 'key' => 'split', 'attribute' => 'user.id', 'allocations' => [
            ['percentage' => 50, 'destination' => ['type' => 'variant', 'variantKey' => 'a']],
            ['percentage' => 50, 'destination' => ['type' => 'variant', 'variantKey' => 'b']],
        ]]],
        constant_rule('a'),
    ]),
    flag('server-only', ['on' => true], [constant_rule('on')], secret: true),
];
$segments = [['key' => 'pro-companies', 'filter' => ['type' => 'context', 'field' => 'company.plan', 'operator' => 'IS', 'values' => ['pro']]]];
$context = ['user' => ['id' => 'user-123', 'name' => 'Ada </script><script>alert(1)</script>'], 'company' => ['id' => 'acme', 'plan' => 'pro'], 'other' => ['region' => 'eu']];

$out = [];
$record = function (string $name, ReflagClient $client, array $context) use (&$out) {
    $bootstrap = $client->getFlagsForBootstrap($context, telemetry: false);
    $values = [];
    foreach (array_keys($bootstrap->toArray()['flags']) as $key) {
        $values[$key] = $client->getFlag($key, null, $context, telemetry: false);
    }
    $out[$name] = ['json' => $bootstrap->toJson(), 'html' => $bootstrap->toHtmlSafeJson(), 'phpValues' => (object) $values];
};

Definitions::clearMemo();
$fake = new FakeReflag();
$fake->queues['/flags'][] = new GuzzleHttp\Psr7\Response(200, [], json_encode(['success' => true, 'protocolVersion' => 2, 'flagStateVersion' => 31, 'flags' => $definitions, 'segments' => $segments], JSON_PRESERVE_ZERO_FRACTION));
$record('synthetic', new ReflagClient(new ReflagOptions(secretKey: 'sec_interop', store: new InMemoryStore(), httpClient: $fake->client, logger: new Reflag\Tests\MemoryLogger())), $context);

Definitions::clearMemo();
$fake = new FakeReflag();
$fake->queues['/flags'][] = new GuzzleHttp\Psr7\Response(200, [], json_encode(['success' => true, 'protocolVersion' => 2, 'flagStateVersion' => 32, 'flags' => $definitions, 'segments' => $segments], JSON_PRESERVE_ZERO_FRACTION));
$record('overridden', new ReflagClient(new ReflagOptions(secretKey: 'sec_interop3', store: new InMemoryStore(), httpClient: $fake->client,
    flagOverrides: ['string' => 'light', 'bool-off' => true, 'object' => ['model' => 'small'], 'server-only' => false])), $context);

Definitions::clearMemo();
$fake = new FakeReflag();
$fake->networkError()->networkError()->networkError()->networkError();
$record('static-fallback', new ReflagClient(new ReflagOptions(secretKey: 'sec_interop2', store: new InMemoryStore(), httpClient: $fake->client,
    fallbackProvider: ReflagFallbackProviders::static(['theme' => 'dark', 'beta' => true]), fetchRetries: 0)), ['user' => ['id' => 'u']]);

Definitions::clearMemo();
$record('offline', new ReflagClient(new ReflagOptions(offline: true, flagOverrides: ['beta' => true])), ['user' => ['id' => 'u']]);

if (getenv('REFLAG_INTEROP_SECRET_KEY')) {
    Definitions::clearMemo();
    $record('live-production', new ReflagClient(new ReflagOptions(secretKey: getenv('REFLAG_INTEROP_SECRET_KEY'), store: new InMemoryStore())), ['user' => ['id' => 'user-123'], 'company' => ['id' => 'acme']]);
}

file_put_contents($argv[1] ?? __DIR__ . '/payloads.json', json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION));
foreach ($out as $name => $s) {
    $flags = json_decode($s['json'], true)['flags'];
    printf("%-16s %2d flags, flagStateVersion=%s\n", $name, count($flags), json_decode($s['json'], true)['flagStateVersion'] ?? '(none)');
}
