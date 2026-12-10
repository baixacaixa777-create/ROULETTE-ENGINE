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

    public function recordOutcome(string $eventKey, array $receipt): void
    {
        $id = $this->outcomeId($eventKey);
        $receipt = self::validateReceipt($receipt);

        $body = json_encode([[
            'simulation_id' => $id,
            'table_id' => $this->tableId,
            'created_at' => (new \DateTimeImmutable(
                'now', new \DateTimeZone('UTC')
            ))->format('Y-m-d\TH:i:s.u\Z'),
            'mode' => 'virtual_only',
            'records' => [],
            'metrics' => [
                'evaluation_type' => 'delivery_outcome',
                'event_key' => $eventKey,
                'receipt' => $receipt,
            ],
        ]], JSON_THROW_ON_ERROR);

        $query = http_build_query(
            ['on_conflict' => 'simulation_id'],
            '', '&', PHP_QUERY_RFC3986
        );

        $response = $this->http->request(
            'POST',
            $this->endpoint . '?' . $query,
            $this->receiptHeaders() + [
                'Content-Type' => 'application/json',
                'Prefer' => 'resolution=ignore-duplicates,return=representation',
            ],
            $body
        );

        $rows = json_decode(
            $response->body, true, 32, JSON_THROW_ON_ERROR
        );

        if (is_array($rows) && array_is_list($rows)) {
            if (count($rows) === 1
                && ($rows[0]['simulation_id'] ?? null) === $id) {
                return;
            }

            if ($rows === []
                && $this->outcome($eventKey) === $receipt) {
                return;
            }
        }

        throw new RuntimeException(
            'Delivery outcome could not be confirmed.'
        );
    }

    public function outcome(string $eventKey): ?array
    {
        $query = http_build_query([
            'select' => 'metrics',
            'simulation_id' => 'eq.' . $this->outcomeId($eventKey),
            'table_id' => 'eq.' . $this->tableId,
            'limit' => '1',
        ], '', '&', PHP_QUERY_RFC3986);

        $response = $this->http->request(
            'GET',
            $this->endpoint . '?' . $query,
            $this->receiptHeaders()
        );

        $rows = json_decode(
            $response->body, true, 32, JSON_THROW_ON_ERROR
        );

        if ($rows === []) {
            return null;
        }

        $metrics = $rows[0]['metrics'] ?? null;

        if (!is_array($metrics)
            || ($metrics['evaluation_type'] ?? null) !== 'delivery_outcome'
            || ($metrics['event_key'] ?? null) !== $eventKey
            || !is_array($metrics['receipt'] ?? null)) {
            throw new RuntimeException(
                'Persisted delivery outcome is invalid.'
            );
        }

        return self::validateReceipt($metrics['receipt']);
    }

    private function outcomeId(string $eventKey): string
    {
        if ($eventKey === '' || strlen($eventKey) > 240) {
            throw new \InvalidArgumentException(
                'Invalid delivery event key.'
            );
        }

        return hash('sha256', 'delivery-outcome:v1:' .
            json_encode(
                [$this->tableId, $eventKey],
                JSON_THROW_ON_ERROR
            ));
    }

    private function receiptHeaders(): array
    {
        return [
            'apikey' => $this->key,
            'Accept' => 'application/json',
        ] + (str_starts_with($this->key, 'sb_secret_')
            ? []
            : ['Authorization' => 'Bearer ' . $this->key]);
    }

    private static function validateReceipt(array $receipt): array
    {
        $status = $receipt['status'] ?? null;
        $messageId = $receipt['message_id'] ?? null;
        $ack = $receipt['acknowledged_at'] ?? null;

        if (!in_array($status, [
            'SENT', 'CANCELLED', 'FAILED', 'UNKNOWN',
        ], true)) {
            throw new \InvalidArgumentException(
                'Invalid delivery outcome status.'
            );
        }

        if ($status === 'SENT') {
            if (!is_int($messageId) || $messageId < 1
                || !is_string($ack)) {
                throw new \InvalidArgumentException(
                    'SENT requires message ID and acknowledgement.'
                );
            }

            $date = \DateTimeImmutable::createFromFormat(
                '!Y-m-d\TH:i:s.u\Z',
                $ack,
                new \DateTimeZone('UTC')
            );

            if ($date === false
                || $date->format('Y-m-d\TH:i:s.u\Z') !== $ack) {
                throw new \InvalidArgumentException(
                    'Invalid delivery acknowledgement timestamp.'
                );
            }
        } elseif ($messageId !== null || $ack !== null) {
            throw new \InvalidArgumentException(
                'Unconfirmed delivery cannot contain a receipt.'
            );
        }

        return [
            'status' => $status,
            'message_id' => $messageId,
            'acknowledged_at' => $ack,
        ];
    }
}
