<?php

declare(strict_types=1);

namespace RouletteEngine\Persistence;

use DateTimeImmutable;
use DateTimeZone;
use JsonException;
use RouletteEngine\Infrastructure\Http\RetryingHttpClient;
use RuntimeException;

/**
 * Append-only operational cycle snapshots stored in the existing simulation_runs table.
 */
final class SupabaseCycleStateRepository
{
    private readonly string $endpoint;

    public function __construct(
        private readonly RetryingHttpClient $http,
        string $supabaseUrl,
        private readonly string $key,
        private readonly string $tableId,
    ) {
        $parts = parse_url($supabaseUrl);
        if (!is_array($parts) || strtolower($parts['scheme'] ?? '') !== 'https'
            || empty($parts['host']) || $key === '' || $tableId === '') {
            throw new \InvalidArgumentException('Supabase cycle-state configuration is invalid.');
        }
        $this->endpoint = rtrim($supabaseUrl, '/') . '/rest/v1/simulation_runs';
    }

    public function latest(): ?array
    {
        $query = http_build_query([
            'select' => 'metrics',
            'table_id' => 'eq.' . $this->tableId,
            'metrics->>evaluation_type' => 'eq.corvo_operational_cycle',
            'order' => 'created_at.desc,simulation_id.desc',
            'limit' => '1',
        ], '', '&', PHP_QUERY_RFC3986);
        $response = $this->http->request('GET', $this->endpoint . '?' . $query, $this->headers());
        try {
            $rows = json_decode($response->body, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('Supabase returned invalid operational-cycle JSON.', 0, $exception);
        }
        if (!is_array($rows) || !array_is_list($rows)) {
            throw new RuntimeException('Supabase returned an unexpected operational-cycle shape.');
        }
        $state = $rows[0]['metrics']['state'] ?? null;
        if ($rows === []) {
            return null;
        }
        if (!is_array($state)) {
            throw new RuntimeException('Persisted operational-cycle state is malformed.');
        }
        return $state;
    }

    public function append(string $roundId, array $state, DateTimeImmutable $settledAt): void
    {
        $simulationId = hash('sha256', 'corvo-cycle:' . $this->tableId . ':' . $roundId);
        $row = [[
            'simulation_id' => $simulationId,
            'table_id' => $this->tableId,
            'created_at' => $settledAt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z'),
            'mode' => 'virtual_only',
            'records' => [],
            'metrics' => [
                'evaluation_type' => 'corvo_operational_cycle',
                'round_id' => $roundId,
                'state' => $state,
            ],
        ]];
        try {
            $body = json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } catch (JsonException $exception) {
            throw new RuntimeException('Could not encode operational-cycle state.', 0, $exception);
        }
        $query = http_build_query(['on_conflict' => 'simulation_id'], '', '&', PHP_QUERY_RFC3986);
        $this->http->request('POST', $this->endpoint . '?' . $query, $this->headers() + [
            'Content-Type' => 'application/json',
            'Prefer' => 'resolution=ignore-duplicates,return=minimal',
        ], $body);
    }

    private function headers(): array
    {
        $headers = ['Accept' => 'application/json', 'apikey' => $this->key];
        if (!str_starts_with($this->key, 'sb_secret_')) {
            $headers['Authorization'] = 'Bearer ' . $this->key;
        }
        return $headers;
    }
}
