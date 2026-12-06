<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/Support/Logger.php';
require dirname(__DIR__) . '/src/Http/Response.php';
require dirname(__DIR__) . '/src/Http/HealthController.php';

use RouletteEngine\Http\HealthController;
use RouletteEngine\Http\Response;
use RouletteEngine\Support\Logger;

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';

if ($method !== 'GET') {
    header('Allow: GET');
    Response::json(405, ['status' => 'error', 'message' => 'Method not allowed']);
    return;
}

$controller = new HealthController();

if ($path === '/health') {
    $controller->health();
    return;
}

if ($path === '/status') {
    $controller->status();
    return;
}

Response::json(404, ['status' => 'error', 'message' => 'Not found']);
Logger::log('warning', 'HTTP route not found', ['method' => $method, 'path' => $path]);
