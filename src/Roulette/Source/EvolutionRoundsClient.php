<?php

declare(strict_types=1);

namespace RouletteEngine\Roulette\Source;

use RouletteEngine\Infrastructure\Http\RetryingHttpClient;
use RouletteEngine\Roulette\Domain\Round;
use RouletteEngine\Roulette\Domain\RoundParser;

final class EvolutionRoundsClient implements RoundsSource
{
    private int $lastDiagnosticAt = 0;

    public function __construct(
        private readonly RetryingHttpClient $httpClient,
        private readonly string $endpoint,
        private readonly RoundParser $parser,
    ) {
        $parts = parse_url($endpoint);
        if (!is_array($parts) || strtolower($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])) {
            throw new \InvalidArgumentException('The roulette API endpoint must use HTTPS.');
        }
    }

    /** @return list<Round> */
    public function fetch(): array
    {
        $response = $this->httpClient->request('GET', $this->endpoint, [
            'Accept' => 'application/json',
            'User-Agent' => 'roulette-engine/collector',
            'Cache-Control' => 'no-cache, no-store, max-age=0',
            'Pragma' => 'no-cache',
        ]);

        $rounds = $this->parser->parseJson($response->body);

        $now = time();

        if ($now - $this->lastDiagnosticAt >= 60) {
            $this->lastDiagnosticAt = $now;
            $latest = $rounds === [] ? null : $rounds[array_key_last($rounds)];

            $headers = [];

            foreach ([
                'date', 'age', 'cache-control',
                'x-cache', 'cf-cache-status',
                'cf-ray', 'server', 'via'
            ] as $name) {
                $headers[$name] = $response->header($name);
            }

            \RouletteEngine\Support\Logger::log(
                'info',
                'Collector HTTP diagnostics',
                [
                    'status' => $response->statusCode,
                    'headers' => $headers,
                    'body_sha256' => hash('sha256', $response->body),
                    'round_count' => count($rounds),
                    'latest_round_id' => $latest?->roundId,
                    'latest_settled_at' => $latest?->settledAt->format(DATE_ATOM),
                    'latest_age_seconds' => $latest === null
                        ? null
                        : $now - $latest->settledAt->getTimestamp(),
                ]
            );
        }

        return $rounds;
    }
}
