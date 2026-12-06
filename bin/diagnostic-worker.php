<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/Support/Logger.php';

use RouletteEngine\Support\Logger;

$running = true;

if (function_exists('pcntl_async_signals') && function_exists('pcntl_signal')) {
    pcntl_async_signals(true);
    pcntl_signal(SIGTERM, static function () use (&$running): void {
        $running = false;
    });
    pcntl_signal(SIGINT, static function () use (&$running): void {
        $running = false;
    });
}

Logger::log('info', 'Diagnostic worker started');

while ($running) {
    Logger::log('info', 'Diagnostic worker heartbeat', [
        'php_version' => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION,
        'memory_usage_bytes' => memory_get_usage(true),
    ]);

    // Short sleep intervals allow prompt shutdown on platforms without pcntl.
    for ($i = 0; $i < 60 && $running; $i++) {
        sleep(1);
    }
}

Logger::log('info', 'Diagnostic worker stopped');
