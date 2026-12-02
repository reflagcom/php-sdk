<?php

// Plain PHP usage. Run: REFLAG_SECRET_KEY=... php examples/basic.php (or REFLAG_OFFLINE=true).

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use Reflag\ReflagClient;
use Reflag\ReflagContext;
use Reflag\ReflagOptions;

$reflag = new ReflagClient(new ReflagOptions(
    secretKey: getenv('REFLAG_SECRET_KEY') ?: null,
    offline: filter_var(getenv('REFLAG_OFFLINE'), FILTER_VALIDATE_BOOL),
    flagOverrides: ['example-theme' => 'dark'],
));

$context = ReflagContext::from([
    'user' => ['id' => 'user-123', 'name' => 'Ada', 'role' => 'admin'],
    'company' => ['id' => 'acme', 'plan' => 'enterprise'],
]);

$flags = $reflag->bind($context);
printf("status:        %s\n", $reflag->status()->name);
printf("new-dashboard: %s\n", $flags->getFlag('new-dashboard') ? 'on' : 'off');
printf("example-theme: %s\n", $flags->getFlag('example-theme', 'light'));
printf("all flags:     %s\n", json_encode($flags->getFlags()));

$flags->track('example-run', ['source' => 'cli']);

// Sends queued telemetry; also runs automatically when the client is destroyed.
$reflag->terminate();
