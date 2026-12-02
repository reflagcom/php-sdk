<?php
// Loopback Reflag stand-in for transport tests. State lives in REFLAG_TEST_STATE (a directory).
$state = getenv('REFLAG_TEST_STATE');
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
file_put_contents("$state/requests.log", json_encode([
    'method' => $_SERVER['REQUEST_METHOD'],
    'path' => $path,
    'query' => $_SERVER['QUERY_STRING'] ?? '',
    'auth' => $_SERVER['HTTP_AUTHORIZATION'] ?? '',
    'ifNoneMatch' => $_SERVER['HTTP_IF_NONE_MATCH'] ?? '',
]) . "\n", FILE_APPEND | LOCK_EX);

if (($_SERVER['HTTP_AUTHORIZATION'] ?? '') !== 'Bearer sec_loopback') {
    http_response_code(401);
    return;
}

if ($path === '/flags') {
    $version = (int) @file_get_contents("$state/version") ?: 1;
    $etag = '"v' . $version . '"';
    if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) {
        http_response_code(304);
        return;
    }
    header('Content-Type: application/json');
    header('ETag: ' . $etag);
    echo json_encode([
        'success' => true,
        'protocolVersion' => 2,
        'flagStateVersion' => $version,
        'flags' => [[
            'key' => 'dash',
            'sourceVersionId' => "dash-$version",
            'variants' => ['on' => true, 'off' => false],
            'rules' => [['id' => 'default', 'filter' => ['type' => 'constant', 'value' => true], 'result' => ['type' => 'variant', 'variantKey' => $version >= 2 ? 'on' : 'off']]],
        ]],
        'segments' => [],
    ]);
    return;
}

if ($path === '/bulk') {
    file_put_contents("$state/bulk.log", file_get_contents('php://input') . "\n", FILE_APPEND | LOCK_EX);
    header('Content-Type: application/json');
    echo '{"success":true}';
    return;
}

if ($path === '/sse/server') {
    header('Content-Type: text/event-stream');
    header('Cache-Control: no-cache');
    while (ob_get_level() > 0) {
        ob_end_flush();
    }
    echo ": connected\n\n";
    flush();
    usleep(300000);
    // Publish version 2, then announce it in a fragmented, CRLF-terminated message.
    file_put_contents("$state/version", '2');
    echo "event: message\r\ndata: {\"name\":\"flags-updated\",";
    flush();
    usleep(100000);
    echo "\"data\":\"{\\\"flagStateVersion\\\":2}\"}\r\n\r\n";
    echo "data: {\"name\":\"something-else\"}\n\n";
    flush();
    usleep(1500000);
    return;
}

http_response_code(404);
