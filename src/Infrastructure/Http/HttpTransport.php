<?php

declare(strict_types=1);

namespace RouletteEngine\Infrastructure\Http;

interface HttpTransport
{
    /** @param array<string, string> $headers */
    public function send(string $method, string $url, array $headers = [], ?string $body = null): HttpResponse;
}
