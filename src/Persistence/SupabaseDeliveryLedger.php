<?php

declare(strict_types=1);

namespace RouletteEngine\Persistence;

use JsonException;
use RouletteEngine\Infrastructure\Http\RetryingHttpClient;
use RuntimeException;

/**
 * Permanent idempotency claims for externally visible Telegram notifications.
 * Claims are written before sending, providing at-most-once attempts across restarts.
 */
final class SupabaseDeliveryLedger
{
    private readonly string $endpoint;

    public function __construct(
        private readonly RetryingHttpClient $http,
        string $supabaseUrl,
        private readonly string $key,
        private readonly string $tableId,
    ) {
        $parts = parse_url($supabaseUrl);
        if (!is_array($parts) || strtolower($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])
            || $key === '' || $tableId === '' || str_contains($key, "\r") || str_contains($key, "\n")) {
            throw new \InvalidArgumentException('Supabase delivery ledger configuration is invalid.');
        }
        $this->endpoint = rtrim($supabaseUrl, '/') . '/rest/v1/simulation_runs';
    }

    /** Returns true only for the process that created this permanent claim. */
    public function claim(string $eventKey, string $eventType, array $metadata = []): bool
    {
        if ($eventKey === '' || strlen($eventKey) > 240
            || !in_array($eventType, [
                'deployment_ready',
                'observed_round',
                'api_unavailable',
                'projection',
                'cycle_direct',
                'cycle_g1',
                'cycle_red',
                'cycle_report',
                'analysis_wait',
            ], true)) {
            throw new \InvalidArgumentException('Supabase delivery claim is invalid.');
        }
        try {
            $simulationId = hash('sha256', $eventKey);
            $body = json_encode([[
                'simulation_id' => $simulationId,
                'table_id' => $this->tableId,
                'created_at' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format(DATE_ATOM),
                'mode' => 'virtual_only',
                'records' => [],
                'metrics' => [
                    'evaluation_type' => 'delivery_claim',
                    'event_key' => $eventKey,
                    'event_type' => $eventType,
                    'metadata' => (object) $metadata,
                ],
            ]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } catch (JsonException $exception) {
            throw new RuntimeException('Could not encode Supabase delivery claim.', 0, $exception);
        }

        $query = http_build_query(['on_conflict' => 'simulation_id'], '', '&', PHP_QUERY_RFC3986);
        $response = $this->http->request('POST', $this->endpoint . '?' . $query, [
            'apikey' => $this->key,
            'Accept' => 'application/json',
            'Content-Type' => 'application/json',
            'Prefer' => 'resolution=ignore-duplicates,return=representation',
        ] + (str_starts_with($this->key, 'sb_secret_')
            ? []
            : ['Authorization' => 'Bearer ' . $this->key]), $body);
        try {
            $rows = json_decode($response->body, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('Supabase returned invalid delivery claim JSON.', 0, $exception);
        }
        if (!is_array($rows) || !array_is_list($rows)) {
            throw new RuntimeException('Supabase returned an unexpected delivery claim shape.');
        }
        return count($rows) === 1
            && is_array($rows[0])
            && ($rows[0]['simulation_id'] ?? null) === $simulationId;
    }
}
