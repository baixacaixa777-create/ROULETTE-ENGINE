<?php

declare(strict_types=1);

namespace RouletteEngine\Persistence;

use DateTimeImmutable;
use DateTimeZone;
use JsonException;
use RouletteEngine\Infrastructure\Http\RetryingHttpClient;
use RouletteEngine\Roulette\Domain\Round;
use RouletteEngine\Roulette\Statistics\ColumnMapper;
use RuntimeException;

final class SupabaseRoundRepository implements RoundRepository
{
    private readonly string $restUrl;
    private readonly RetryingHttpClient $httpClient;

    public function __construct(
        RetryingHttpClient $httpClient,
        string $supabaseUrl,
        private readonly string $serviceRoleKey,
    ) {
        $parts = parse_url($supabaseUrl);
        if (
            !is_array($parts)
            || strtolower($parts['scheme'] ?? '') !== 'https'
            || empty($parts['host'])
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['query'])
            || isset($parts['fragment'])
        ) {
            throw new \InvalidArgumentException('SUPABASE_URL must be a valid HTTPS URL.');
        }
        if (trim($serviceRoleKey) === '') {
            throw new \InvalidArgumentException('SUPABASE_SERVICE_ROLE_KEY is required.');
        }
        if (str_contains($serviceRoleKey, "\r") || str_contains($serviceRoleKey, "\n")) {
            throw new \InvalidArgumentException('SUPABASE_SERVICE_ROLE_KEY contains invalid characters.');
        }

        $this->restUrl = rtrim($supabaseUrl, '/') . '/rest/v1/roulette_rounds';
        $this->httpClient = $httpClient;
    }

    public function latestSettledAt(string $tableId): ?DateTimeImmutable
    {
        $query = http_build_query([
            'select' => 'settled_at',
            'table_id' => 'eq.' . $tableId,
            'order' => 'settled_at.desc',
            'limit' => '1',
        ], '', '&', PHP_QUERY_RFC3986);
        $response = $this->httpClient->request(
            'GET',
            $this->restUrl . '?' . $query,
            $this->headers()
        );

        try {
            $rows = json_decode($response->body, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('Supabase returned invalid JSON.', 0, $exception);
        }

        if (!is_array($rows) || !array_is_list($rows)) {
            throw new RuntimeException('Supabase returned an unexpected response shape.');
        }
        if ($rows === []) {
            return null;
        }

        $latestRow = $rows[0] ?? null;
        $timestamp = is_array($latestRow) ? ($latestRow['settled_at'] ?? null) : null;
        if (!is_string($timestamp)) {
            throw new RuntimeException('Supabase latest-round query returned no timestamp.');
        }

        return (new DateTimeImmutable($timestamp))->setTimezone(new DateTimeZone('UTC'));
    }

    /** @return list<Round> Chronologically ordered historical results. */
    public function latestRounds(string $tableId, int $limit = 500): array
    {
        if ($tableId === '' || $limit < 1 || $limit > 5000) {
            throw new \InvalidArgumentException('Historical round query parameters are invalid.');
        }
        $query = http_build_query([
            'select' => 'round_id,table_id,number,color,parity,started_at,settled_at',
            'table_id' => 'eq.' . $tableId,
            'order' => 'settled_at.desc,round_id.desc',
            'limit' => (string) $limit,
        ], '', '&', PHP_QUERY_RFC3986);
        $response = $this->httpClient->request('GET', $this->restUrl . '?' . $query, $this->headers());
        try {
            $rows = json_decode($response->body, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('Supabase returned invalid historical rounds JSON.', 0, $exception);
        }
        if (!is_array($rows) || !array_is_list($rows)) {
            throw new RuntimeException('Supabase returned an unexpected historical rounds shape.');
        }

        $mapper = new ColumnMapper();
        $rounds = [];
        foreach ($rows as $row) {
            if (!is_array($row)
                || !is_string($row['round_id'] ?? null)
                || !is_string($row['table_id'] ?? null)
                || !is_int($row['number'] ?? null)
                || !is_string($row['color'] ?? null)
                || !is_string($row['parity'] ?? null)
                || !is_string($row['started_at'] ?? null)
                || !is_string($row['settled_at'] ?? null)
                || $row['table_id'] !== $tableId) {
                throw new RuntimeException('Supabase returned an invalid historical round row.');
            }
            $rounds[] = new Round(
                $row['round_id'],
                $row['table_id'],
                $row['number'],
                $mapper->map($row['number']),
                $row['color'],
                $row['parity'],
                (new DateTimeImmutable($row['started_at']))->setTimezone(new DateTimeZone('UTC')),
                (new DateTimeImmutable($row['settled_at']))->setTimezone(new DateTimeZone('UTC')),
            );
        }
        usort($rounds, static fn (Round $a, Round $b): int => ($a->settledAt <=> $b->settledAt) ?: ($a->roundId <=> $b->roundId));
        return $rounds;
    }

    public function persist(array $rounds, DateTimeImmutable $collectedAt): void
    {
        if ($rounds === []) {
            return;
        }

        $rows = array_map(
            static fn (Round $round): array => $round->toDatabaseRow($collectedAt),
            $rounds
        );

        try {
            $body = json_encode($rows, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        } catch (JsonException $exception) {
            throw new RuntimeException('Could not encode sanitized round rows.', 0, $exception);
        }

        $this->httpClient->request(
            'POST',
            $this->restUrl . '?on_conflict=round_id',
            $this->headers() + [
                'Content-Type' => 'application/json',
                'Prefer' => 'resolution=ignore-duplicates,return=minimal',
            ],
            $body
        );
    }

    /** @return array<string, string> */
    private function headers(): array
    {
        $headers = [
            'Accept' => 'application/json',
            'apikey' => $this->serviceRoleKey,
        ];

        // Supabase's newer sb_secret keys are opaque API keys, not JWTs.
        // Legacy service_role keys still need to be sent as a Bearer token.
        if (!str_starts_with($this->serviceRoleKey, 'sb_secret_')) {
            $headers['Authorization'] = 'Bearer ' . $this->serviceRoleKey;
        }

        return $headers;
    }
}
