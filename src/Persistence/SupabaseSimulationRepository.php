<?php

declare(strict_types=1);

namespace RouletteEngine\Persistence;

use JsonException;
use RouletteEngine\Infrastructure\Http\RetryingHttpClient;
use RuntimeException;

final class SupabaseSimulationRepository
{
    private readonly string $endpoint;

    public function __construct(
        private readonly RetryingHttpClient $http,
        string $supabaseUrl,
        private readonly string $key,
    ) {
        $parts = parse_url($supabaseUrl);
        if (!is_array($parts) || strtolower($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])
            || $key === '' || str_contains($key, "\r") || str_contains($key, "\n")) {
            throw new \InvalidArgumentException('Supabase simulation repository configuration is invalid.');
        }
        $this->endpoint = rtrim($supabaseUrl, '/') . '/rest/v1/simulation_runs';
    }

    /** Persist the complete virtual trial history, including no-trial rounds and losses. */
    public function append(array $simulation): void
    {
        if (($simulation['mode'] ?? null) !== 'virtual_only'
            || !is_string($simulation['simulation_id'] ?? null)
            || !is_string($simulation['table_id'] ?? null)
            || !is_string($simulation['created_at'] ?? null)
            || !is_array($simulation['records'] ?? null)
            || !is_array($simulation['metrics'] ?? null)) {
            throw new \InvalidArgumentException('Only complete virtual simulation reports can be persisted.');
        }
        $row = [
            'simulation_id' => $simulation['simulation_id'],
            'table_id' => $simulation['table_id'],
            'created_at' => $simulation['created_at'],
            'mode' => 'virtual_only',
            'records' => $simulation['records'],
            'metrics' => $simulation['metrics'],
        ];
        try {
            $body = json_encode([$row], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        } catch (JsonException $exception) {
            throw new RuntimeException('Could not encode simulation audit record.', 0, $exception);
        }
        $headers = [
            'apikey' => $this->key,
            'Content-Type' => 'application/json',
            'Prefer' => 'return=minimal',
        ];
        if (!str_starts_with($this->key, 'sb_secret_')) {
            $headers['Authorization'] = 'Bearer ' . $this->key;
        }
        $this->http->request('POST', $this->endpoint, $headers, $body);
    }

    /** @return list<array<string,mixed>> */
    public function latest(int $limit = 50): array
    {
        if ($limit < 1 || $limit > 200) {
            throw new \InvalidArgumentException('Simulation history limit must be between 1 and 200.');
        }
        $query = http_build_query([
            'select' => 'simulation_id,table_id,created_at,mode,metrics',
            'order' => 'created_at.desc',
            'limit' => (string) $limit,
        ], '', '&', PHP_QUERY_RFC3986);
        $headers = ['apikey' => $this->key, 'Accept' => 'application/json'];
        if (!str_starts_with($this->key, 'sb_secret_')) {
            $headers['Authorization'] = 'Bearer ' . $this->key;
        }
        try {
            $rows = json_decode(
                $this->http->request('GET', $this->endpoint . '?' . $query, $headers)->body,
                true,
                512,
                JSON_THROW_ON_ERROR
            );
        } catch (JsonException $exception) {
            throw new RuntimeException('Supabase returned invalid simulation history JSON.', 0, $exception);
        }
        if (!is_array($rows) || !array_is_list($rows)) {
            throw new RuntimeException('Supabase returned an unexpected simulation history shape.');
        }
        return $rows;
    }
}
