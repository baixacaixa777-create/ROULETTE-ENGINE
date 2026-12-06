<?php

declare(strict_types=1);

namespace RouletteEngine\Infrastructure\Http;

final class StreamHttpTransport implements HttpTransport
{
    public function __construct(private readonly int $timeoutSeconds)
    {
        if ($timeoutSeconds < 1 || $timeoutSeconds > 120) {
            throw new \InvalidArgumentException('HTTP timeout must be between 1 and 120 seconds.');
        }
    }

    public function send(string $method, string $url, array $headers = [], ?string $body = null): HttpResponse
    {
        $requestHeaders = [];
        foreach ($headers as $name => $value) {
            $requestHeaders[] = $name . ': ' . $value;
        }

        $context = stream_context_create([
            'http' => [
                'method' => strtoupper($method),
                'header' => implode("\r\n", $requestHeaders),
                'content' => $body ?? '',
                'timeout' => $this->timeoutSeconds,
                'ignore_errors' => true,
                // Do not forward Supabase service-role headers to redirect targets.
                'follow_location' => 0,
                'max_redirects' => 0,
                'protocol_version' => 1.1,
            ],
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
            ],
        ]);

        $responseBody = @file_get_contents($url, false, $context);
        $responseHeaders = $http_response_header ?? [];
        $statusCode = null;
        $parsedHeaders = [];

        foreach ($responseHeaders as $headerLine) {
            if (preg_match('/^HTTP\/\S+\s+(\d{3})/', $headerLine, $matches) === 1) {
                $statusCode = (int) $matches[1];
                $parsedHeaders = [];
                continue;
            }

            $separator = strpos($headerLine, ':');
            if ($separator !== false) {
                $parsedHeaders[strtolower(trim(substr($headerLine, 0, $separator)))] =
                    trim(substr($headerLine, $separator + 1));
            }
        }

        if ($statusCode === null || $responseBody === false) {
            throw new HttpTransportException('HTTP transport failed or timed out.');
        }

        return new HttpResponse($statusCode, $responseBody, $parsedHeaders);
    }
}
