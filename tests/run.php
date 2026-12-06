<?php

declare(strict_types=1);

function assertSameValue(mixed $expected, mixed $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(sprintf(
            "%s\nExpected: %s\nActual: %s",
            $message,
            var_export($expected, true),
            var_export($actual, true)
        ));
    }
}

$port = random_int(20000, 45000);
$command = sprintf(
    '%s -S 127.0.0.1:%d -t %s %s',
    escapeshellarg(PHP_BINARY),
    $port,
    escapeshellarg(dirname(__DIR__) . '/public'),
    escapeshellarg(dirname(__DIR__) . '/public/router.php')
);
$process = proc_open($command, [
    0 => ['pipe', 'r'],
    1 => ['pipe', 'w'],
    2 => ['pipe', 'w'],
], $pipes);

if (!is_resource($process)) {
    throw new RuntimeException('Could not start PHP built-in server.');
}

fclose($pipes[0]);
stream_set_blocking($pipes[1], false);
stream_set_blocking($pipes[2], false);

try {
    $baseUrl = "http://127.0.0.1:{$port}";
    $ready = false;
    for ($attempt = 0; $attempt < 50; $attempt++) {
        $response = @file_get_contents($baseUrl . '/health');
        if ($response !== false) {
            $ready = true;
            break;
        }
        usleep(100_000);
    }
    assertSameValue(true, $ready, 'HTTP server should start and respond.');
    assertSameValue(['status' => 'ok'], json_decode($response, true), 'GET /health payload.');

    $status = file_get_contents($baseUrl . '/status');
    $statusPayload = json_decode($status === false ? '' : $status, true);
    assertSameValue('ok', $statusPayload['status'] ?? null, 'GET /status status.');
    assertSameValue('roulette-engine', $statusPayload['application'] ?? null, 'GET /status application.');
    assertSameValue(PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION, $statusPayload['php_version'] ?? null, 'GET /status PHP version.');
    assertSameValue(false, array_key_exists('database_url', $statusPayload ?? []), 'Status must not expose credentials.');

    $context = stream_context_create(['http' => ['ignore_errors' => true]]);
    $notFound = file_get_contents($baseUrl . '/unknown', false, $context);
    assertSameValue(true, is_string($notFound), 'Unknown route should return a JSON error payload.');
    assertSameValue(true, str_contains($http_response_header[0] ?? '', '404'), 'Unknown route should return HTTP 404.');

    echo "PASS HTTP health and status routes\n";
    echo "PASS HTTP unknown route\n";
} finally {
    proc_terminate($process);
    foreach ([1, 2] as $index) {
        if (isset($pipes[$index]) && is_resource($pipes[$index])) {
            fclose($pipes[$index]);
        }
    }
    proc_close($process);
}
