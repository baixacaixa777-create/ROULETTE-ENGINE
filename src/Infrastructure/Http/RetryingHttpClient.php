<?php

declare(strict_types=1);

namespace RouletteEngine\Infrastructure\Http;

use Closure;

final class RetryingHttpClient
{
    private readonly Closure $sleeper;

    public function __construct(
        private readonly HttpTransport $transport,
        private readonly int $maxAttempts = 3,
        private readonly int $baseDelayMilliseconds = 500,
        ?callable $sleeper = null,
    ) {
        if ($maxAttempts < 1 || $baseDelayMilliseconds < 0) {
            throw new \InvalidArgumentException('Invalid HTTP retry configuration.');
        }

        $this->sleeper = $sleeper !== null
            ? Closure::fromCallable($sleeper)
            : static function (int $milliseconds): void {
                usleep($milliseconds * 1000);
            };
    }

    /** @param array<string, string> $headers */
    public function request(string $method, string $url, array $headers = [], ?string $body = null): HttpResponse
    {
        for ($attempt = 1; $attempt <= $this->maxAttempts; $attempt++) {
            try {
                $response = $this->transport->send($method, $url, $headers, $body);
            } catch (HttpTransportException $exception) {
                if ($attempt === $this->maxAttempts) {
                    throw new HttpException('HTTP request failed after retries.', null, $exception);
                }

                ($this->sleeper)($this->delayForAttempt($attempt));
                continue;
            }

            if ($response->statusCode >= 200 && $response->statusCode < 300) {
                return $response;
            }

            $retryable = $response->statusCode === 408
                || $response->statusCode === 429
                || $response->statusCode >= 500;

            if (!$retryable || $attempt === $this->maxAttempts) {
                throw new HttpException(
                    'HTTP request returned a non-success status.',
                    $response->statusCode,
                    null,
                    substr($response->body, 0, 4096)
                );
            }

            $delay = $this->delayForAttempt($attempt);
            $retryAfter = $response->header('retry-after');
            if ($retryAfter !== null && ctype_digit($retryAfter)) {
                $delay = max($delay, min(30_000, (int) $retryAfter * 1000));
            }

            ($this->sleeper)($delay);
        }

        throw new HttpException('HTTP request failed after retries.');
    }

    private function delayForAttempt(int $attempt): int
    {
        return min(30_000, $this->baseDelayMilliseconds * (2 ** ($attempt - 1)));
    }
}
