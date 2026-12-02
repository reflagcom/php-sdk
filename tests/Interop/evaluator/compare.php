<?php
// Compares PHP's evaluator and context flattening with generate.mjs output; exits 1 on any mismatch.
// Usage: php compare.php <cases.json> [mismatches.json]
require __DIR__ . '/../../../vendor/autoload.php';
use Reflag\Internal\{Compat, Evaluator, Json};
$cases = json_decode(file_get_contents($argv[1]));
$now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
$mismatch = []; $results = 0; $resolved = 0; $codes = [];
foreach ($cases as $i => $case) {
    $flags = [];
    foreach ($case->collection->flags as $flag) { $native = Json::toNative($flag); $native['variants'] = get_object_vars($flag->variants); $flags[] = $native; }
    $evaluator = new Evaluator($flags, Json::toNative($case->collection->segments));
    foreach ($case->runs as $r => $run) {
        $ctx = get_object_vars($run->context);
        $flat = Compat::flattenContext($ctx);
        if (Json::stringify((object) $flat, true) !== Json::stringify($run->flat, true)) {
            $mismatch[] = ['kind' => 'flatten', 'case' => $i, 'run' => $r, 'php' => Json::stringify($flat, true), 'js' => Json::stringify($run->flat, true)];
        }
        $all = $evaluator->evaluateAll($ctx, $now);
        foreach ($run->flags as $key => $expected) {
            $results++; $resolved += $expected->resolved ? 1 : 0;
            foreach ($expected->errors as $e) { $codes[$e->code] = ($codes[$e->code] ?? 0) + 1; }
            $p = Json::stringify($all[$key], true); $j = Json::stringify($expected, true);
            if ($p !== $j) $mismatch[] = ['kind' => 'flag', 'case' => $i, 'run' => $r, 'flag' => $key, 'php' => $p, 'js' => $j];
        }
    }
}
ksort($codes);
echo "flag results compared: $results (resolved $resolved), errors by code: ", json_encode($codes), "\n";
echo "mismatches: ", count($mismatch), "\n";
if (isset($argv[2])) {
    file_put_contents($argv[2], json_encode($mismatch, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
}
foreach (array_slice($mismatch, 0, 3) as $m) {
    echo json_encode($m, JSON_UNESCAPED_UNICODE), "\n";
}
exit($mismatch === [] ? 0 : 1);
