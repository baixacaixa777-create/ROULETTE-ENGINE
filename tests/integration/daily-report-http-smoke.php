<?php

declare(strict_types=1);

$base = $argv[1] ?? 'http://127.0.0.1:18766';
$token = $argv[2] ?? '';

if ($token === '') {
    fwrite(STDERR, "Pass an isolated admin token.\n");
    exit(2);
}

function request(string $method, string $url, ?string $token = null): array
{
    $headers = [];
    if ($token !== null) {
        $headers[] = 'Authorization: Bearer ' . $token;
    }
    $context = stream_context_create([
        'http' => [
            'method' => $method,
            'header' => implode("\r\n", $headers),
            'ignore_errors' => true,
            'timeout' => 3,
        ],
    ]);
    $body = @file_get_contents($url, false, $context);
    $responseHeaders = $http_response_header ?? [];
    preg_match('/\s(\d{3})\s/', $responseHeaders[0] ?? '', $matches);

    return [(int) ($matches[1] ?? 0), $body === false ? '' : $body];
}

$checks = [
    ['GET /health', 'GET', '/health', null, 200],
    ['HEAD /health', 'HEAD', '/health', null, 200],
    ['GET /status', 'GET', '/status', null, 200],
    ['GET /admin unauthenticated', 'GET', '/admin', null, 401],
    ['GET /admin authenticated', 'GET', '/admin', $token, 200],
    ['unknown route', 'GET', '/__daily-report-smoke-not-found__', null, 404],
];

foreach ($checks as [$label, $method, $path, $auth, $expected]) {
    $result = null;
    for ($attempt = 0; $attempt < 20; $attempt++) {
        try {
            $result = request($method, $base . $path, $auth);
            if ($result[0] !== 0) {
                break;
            }
        } catch (Throwable) {
        }
        usleep(100_000);
    }
    if ($result === null || $result[0] !== $expected) {
        fwrite(STDERR, "FAIL {$label}: expected HTTP {$expected}, got " . ($result[0] ?? 0) . "\n");
        exit(1);
    }
    if ($method === 'HEAD' && $result[1] !== '') {
        fwrite(STDERR, "FAIL {$label}: response body was not empty\n");
        exit(1);
    }
    echo "PASS {$label}: HTTP {$expected}" . ($method === 'HEAD' ? ', empty body' : '') . "\n";
}
