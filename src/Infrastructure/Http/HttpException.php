<?php

declare(strict_types=1);

namespace RouletteEngine\Infrastructure\Http;

use RuntimeException;

final class HttpException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly ?int $statusCode = null,
        ?\Throwable $previous = null,
        public readonly ?string $responseBody = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
