<?php

/**
 * Router of the test server. Writes every request down before it answers; the header
 * `x-scenario` says how to answer the first request, the following ones succeed.
 */

declare(strict_types=1);

$log = (string) getenv('REQUEST_LOG');
if ($_SERVER['REQUEST_URI'] === '/requests') {
    // The server takes one request at a time, so everything sent before is in the log.
    echo file_get_contents($log);

    return;
}

$scenario = $_SERVER['HTTP_X_SCENARIO'] ?? '';
$isFirst = trim((string) file_get_contents($log)) === '';
file_put_contents($log, json_encode([
    'method' => $_SERVER['REQUEST_METHOD'],
    'uri' => $_SERVER['REQUEST_URI'],
    'key' => $_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? null,
    'apiKey' => $_SERVER['HTTP_X_API_KEY'] ?? null,
    'body' => file_get_contents('php://input'),
]) . "\n", FILE_APPEND);

header('Content-Type: application/json');
$body = '{"id":"p1","orderId":"o1","status":"PENDING","redirectUrl":null}';

if (!$isFirst || $scenario === '') {
    echo $body;
} elseif ($scenario === 'slow') {
    usleep(700000);
    echo $body;
} elseif ($scenario === 'busy') {
    http_response_code(503);
} elseif ($scenario === 'refused by provider') {
    http_response_code(502);
    echo '{"code":"UNKNOWN","message":"Refused","paymentId":"p1"}';
} elseif ($scenario === 'redirect') {
    header('Location: http://' . $_SERVER['HTTP_HOST'] . '/elsewhere', true, 307);
} elseif ($scenario === 'cut body') {
    header('Content-Length: 1000');
    echo substr($body, 0, 20);
} elseif ($scenario === 'stuck body') {
    header('Content-Length: ' . strlen($body));
    echo substr($body, 0, 20);
    flush();
    usleep(1200000);
}
