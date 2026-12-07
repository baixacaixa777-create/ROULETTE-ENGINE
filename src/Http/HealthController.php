<?php

declare(strict_types=1);

namespace RouletteEngine\Http;

final class HealthController
{
    public function health(bool $headersOnly = false): void
    {
        Response::json(200, ['status' => 'ok'], $headersOnly);
    }

    public function status(): void
    {
        Response::json(200, [
            'status' => 'ok',
            'application' => getenv('APP_NAME') ?: 'roulette-engine',
            'environment' => getenv('APP_ENV') ?: 'production',
            'php_version' => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION,
        ]);
    }
}
