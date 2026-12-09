<?php

declare(strict_types=1);

namespace RouletteEngine\Persistence;

use DateTimeImmutable;
use DateTimeZone;
use JsonException;
use RouletteEngine\Infrastructure\Http\RetryingHttpClient;
use RuntimeException;

/** Durable daily report snapshots and concurrency-safe Telegram delivery state. */
final class SupabaseDailyReportRepository
{
    private readonly string $rest;

    public function __construct(
        private readonly RetryingHttpClient $http,
        string $url,
        private readonly string $key,
        private readonly string $tableId,
    ) {
        $parts = parse_url($url);
        if (!is_array($parts) || strtolower($parts['scheme'] ?? '') !== 'https'
            || empty($parts['host']) || $key === '' || $tableId === '') {
            throw new \InvalidArgumentException('Supabase daily-report configuration is invalid.');
        }
        $this->rest = rtrim($url, '/') . '/rest/v1/';
    }

    /** @return list<array<string,mixed>> */
    public function checkpoints(string $fromUtc, string $toUtc): array
    {
        $query = http_build_query([
            'select' => 'metrics',
            'table_id' => 'eq.' . $this->tableId,
            'mode' => 'eq.virtual_only',
            'metrics->>evaluation_type' => 'eq.corvo_operational_cycle',
            'order' => 'created_at.asc,simulation_id.asc',
            'limit' => '10000',
        ], '', '&', PHP_QUERY_RFC3986)
            . '&metrics-%3E%3Ebased_on_settled_at=gte.' . rawurlencode($fromUtc)
            . '&metrics-%3E%3Ebased_on_settled_at=lt.' . rawurlencode($toUtc);
        $rows = $this->decode($this->http->request('GET', $this->rest . 'simulation_runs?' . $query, $this->headers())->body);
        $states = [];
        $seen = [];
        foreach ($rows as $row) {
            $state = $row['metrics']['state'] ?? null;
            if (!is_array($state)) {
                continue;
            }
            $id = $state['last_processed_round_id'] ?? null;
            if (is_string($id) && $id !== '' && isset($seen[$id])) {
                continue;
            }
            // Decision-only/unverifiable records must never be counted in daily totals.
            if (($state['decision_unverifiable'] ?? false) === true) {
                continue;
            }
            if (!is_string($state['last_settled_at'] ?? null) || !is_array($state['last_events'] ?? null)) {
                continue;
            }
            if (is_string($id) && $id !== '') {
                $seen[$id] = true;
            }
            $states[] = $state;
        }
        return $states;
    }

    /** @return list<array{date:string,summary:array<string,mixed>}> */
    public function reportsNeedingDelivery(): array
    {
        $query = http_build_query([
            'select' => 'report_date,counts,resolved,hit_rate,pending_at_close',
            'table_id' => 'eq.' . $this->tableId,
            'delivery_state' => 'in.(PENDING,FAILED)',
            'order' => 'report_date.asc',
            'limit' => '1000',
        ], '', '&', PHP_QUERY_RFC3986);
        $rows = $this->decode($this->http->request('GET', $this->rest . 'daily_cycle_reports?' . $query, $this->headers())->body);
        $reports = [];
        foreach ($rows as $row) {
            $reports[] = ['date' => (string) $row['report_date'], 'summary' => [
                'counts' => $row['counts'], 'resolved' => $row['resolved'],
                'hit_rate' => $row['hit_rate'], 'pending_at_close' => $row['pending_at_close'],
            ]];
        }
        return $reports;
    }

    /** @return array<string,mixed>|null */
    public function latest(): ?array
    {
        $query = http_build_query([
            'select' => 'report_date,counts,resolved,hit_rate,delivery_state',
            'table_id' => 'eq.' . $this->tableId,
            'order' => 'report_date.desc',
            'limit' => '1',
        ], '', '&', PHP_QUERY_RFC3986);
        $rows = $this->decode($this->http->request('GET', $this->rest . 'daily_cycle_reports?' . $query, $this->headers())->body);
        if ($rows === []) {
            return null;
        }
        $row = $rows[0];
        return [
            'report_date' => $row['report_date'] ?? null,
            'counts' => $row['counts'] ?? null,
            'resolved' => $row['resolved'] ?? null,
            'hit_rate' => $row['hit_rate'] ?? null,
            'delivery_state' => $row['delivery_state'] ?? null,
        ];
    }

    /** @return array<string,mixed> */
    public function close(string $date, array $summary): array
    {
        $body = [[
            'p_table_id' => $this->tableId,
            'p_report_date' => $date,
            'p_timezone' => 'America/Sao_Paulo',
            'p_counts' => (object) $summary['counts'],
            'p_resolved' => $summary['resolved'],
            'p_hit_rate' => $summary['hit_rate'],
            'p_pending_at_close' => $summary['pending_at_close'],
        ]];
        $rows = $this->decode($this->http->request('POST', $this->rest . 'rpc/corvo_close_daily_report', $this->headers() + [
            'Content-Type' => 'application/json',
        ], $this->encode($body))->body);
        if (!isset($rows[0]) || !is_array($rows[0])) {
            throw new RuntimeException('Supabase did not confirm daily report persistence.');
        }
        return $rows[0];
    }

    public function claim(string $date): bool
    {
        $confirmed = $this->decodeBoolean($this->http->request('POST', $this->rest . 'rpc/corvo_claim_daily_report', $this->headers() + [
            'Content-Type' => 'application/json',
        ], $this->encode(['p_table_id' => $this->tableId, 'p_report_date' => $date]))->body);
        return $confirmed;
    }

    public function finish(string $date, string $state): void
    {
        $confirmed = $this->decodeBoolean($this->http->request('POST', $this->rest . 'rpc/corvo_finish_daily_report', $this->headers() + [
            'Content-Type' => 'application/json',
        ], $this->encode([
            'p_table_id' => $this->tableId,
            'p_report_date' => $date,
            'p_delivery_state' => $state,
        ]))->body);
        if (!$confirmed) {
            throw new RuntimeException('Daily report delivery state transition was not confirmed.');
        }
    }

    /** @return list<array{date:string,summary:array<string,mixed>}> */
    public function pending(string $throughDate): array
    {
        $query = http_build_query([
            'select' => 'report_date,counts,resolved,hit_rate,pending_at_close',
            'table_id' => 'eq.' . $this->tableId,
            'report_date' => 'lte.' . $throughDate,
            'delivery_state' => 'in.(PENDING,FAILED)',
            'order' => 'report_date.asc',
        ], '', '&', PHP_QUERY_RFC3986);
        $rows = $this->decode($this->http->request('GET', $this->rest . 'daily_cycle_reports?' . $query, $this->headers())->body);
        $pending = [];
        foreach ($rows as $row) {
            $pending[] = ['date' => (string) $row['report_date'], 'summary' => [
                'counts' => $row['counts'],
                'resolved' => $row['resolved'],
                'hit_rate' => $row['hit_rate'],
                'pending_at_close' => $row['pending_at_close'],
            ]];
        }
        return $pending;
    }

    private function headers(): array
    {
        return ['Accept' => 'application/json', 'apikey' => $this->key]
            + (str_starts_with($this->key, 'sb_secret_') ? [] : ['Authorization' => 'Bearer ' . $this->key]);
    }

    private function encode(mixed $value): string
    {
        try {
            return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } catch (JsonException $e) {
            throw new RuntimeException('Could not encode daily report data.', 0, $e);
        }
    }

    private function decodeBoolean(string $body): bool
    {
        try {
            $value = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException('Invalid daily report RPC JSON.', 0, $e);
        }

        if (!is_bool($value)) {
            throw new RuntimeException('Daily report RPC did not return a boolean.');
        }

        return $value;
    }

    private function decode(string $body): array
    {
        try {
            $rows = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException('Supabase returned invalid daily report JSON.', 0, $e);
        }
        if (!is_array($rows) || !array_is_list($rows)) {
            throw new RuntimeException('Supabase returned an unexpected daily report response.');
        }
        return $rows;
    }

    /** @return list<string> */
    public function closedDates(): array
    {
        $query = http_build_query([
            'select' => 'report_date',
            'table_id' => 'eq.' . $this->tableId,
            'order' => 'report_date.asc',
            'limit' => '10000',
        ], '', '&', PHP_QUERY_RFC3986);
        $rows = $this->decode($this->http->request(
            'GET',
            $this->rest . 'daily_cycle_reports?' . $query,
            $this->headers()
        )->body);
        $dates = [];
        foreach ($rows as $row) {
            if (is_string($row['report_date'] ?? null)
                && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $row['report_date']) === 1) {
                $dates[] = $row['report_date'];
            }
        }
        return $dates;
    }

    /** @return array{date:string,summary:array<string,mixed>,delivery_state:string}|null */
    public function latestReport(): ?array
    {
        $query = http_build_query([
            'select' => 'report_date,counts,resolved,hit_rate,pending_at_close,delivery_state',
            'table_id' => 'eq.' . $this->tableId,
            'order' => 'report_date.desc',
            'limit' => '1',
        ], '', '&', PHP_QUERY_RFC3986);
        $rows = $this->decode($this->http->request(
            'GET',
            $this->rest . 'daily_cycle_reports?' . $query,
            $this->headers(),
        )->body);
        if ($rows === []) {
            return null;
        }
        $row = $rows[0];
        if (!is_string($row['report_date'] ?? null) || !is_array($row['counts'] ?? null)) {
            throw new RuntimeException('Supabase returned an invalid daily report.');
        }
        return [
            'date' => $row['report_date'],
            'summary' => [
                'date' => $row['report_date'],
                'timezone' => 'America/Sao_Paulo',
                'counts' => $row['counts'],
                'resolved' => (int) ($row['resolved'] ?? 0),
                'hit_rate' => $row['hit_rate'] ?? null,
                'pending_at_close' => $row['pending_at_close'] ?? [],
            ],
            'delivery_state' => (string) ($row['delivery_state'] ?? 'PENDING'),
        ];
    }
}
