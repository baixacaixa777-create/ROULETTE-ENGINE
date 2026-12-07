<?php

declare(strict_types=1);

namespace RouletteEngine\Http;

final class Response
{
    /** @param array<string, mixed> $payload */
    public static function json(int $status, array $payload, bool $headersOnly = false): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');

        if (!$headersOnly) {
            echo json_encode(
                $payload,
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
            );
        }
    }
}
