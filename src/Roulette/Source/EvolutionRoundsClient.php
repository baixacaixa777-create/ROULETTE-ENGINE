<?php

declare(strict_types=1);

namespace RouletteEngine\Roulette\Source;

use RouletteEngine\Infrastructure\Http\RetryingHttpClient;
use RouletteEngine\Roulette\Domain\Round;
use RouletteEngine\Roulette\Domain\RoundParser;

final class EvolutionRoundsClient implements RoundsSource
{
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
        ]);

        return $this->parser->parseJson($response->body);
    }
}
