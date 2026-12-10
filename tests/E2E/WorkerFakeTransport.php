<?php

declare(strict_types=1);

namespace RouletteEngine\Tests\E2E;

use RouletteEngine\Infrastructure\Http\HttpResponse;
use RouletteEngine\Infrastructure\Http\HttpTransport;
use RuntimeException;

/**
 * A deterministic, file-backed PostgREST/API/Telegram double.
 *
 * The state file must be located in a caller-created isolated directory.
 */
final class WorkerFakeTransport implements HttpTransport
{
    private readonly string $statePath;
    private readonly string $roundsPath;
    private readonly string $telegramPath;
    private readonly string $clockPath;

    public function __construct()
    {
        $directory = getenv('COLLECTOR_E2E_DIR');
        if (!is_string($directory) || $directory === '' || !is_dir($directory)) {
            throw new RuntimeException('E2E requires an existing isolated COLLECTOR_E2E_DIR.');
        }
        $this->statePath = $directory . DIRECTORY_SEPARATOR . 'supabase-state.json';
        $this->roundsPath = $directory . DIRECTORY_SEPARATOR . 'rounds.json';
        $this->telegramPath = $directory . DIRECTORY_SEPARATOR . 'telegram-outbox.jsonl';
        $this->clockPath = $directory . DIRECTORY_SEPARATOR . 'clock.json';
        if (!is_file($this->roundsPath) || !is_file($this->clockPath)) {
            throw new RuntimeException('E2E rounds or clock fixture file is missing.');
        }
        if (!is_file($this->statePath)) {
            $this->writeState([
                'rounds' => [], 'runs' => [], 'daily_cycle_reports' => [],
                'cycle_state' => null, 'delivery_state' => [],
            ]);
        }
        if (!is_file($this->telegramPath)) {
            file_put_contents($this->telegramPath, '');
        }
    }

    public function send(string $method, string $url, array $headers = [], ?string $body = null): HttpResponse
    {
        if (str_contains($url, 'e2e.telegram.invalid/')) {
            $payload = $this->decodeBody($body);
            if (!is_string($payload['text'] ?? null) || $payload['text'] === '') {
                throw new RuntimeException('Fake Telegram received an empty message.');
            }
            if (strtoupper($method) !== 'POST' || !str_ends_with($url, '/sendMessage')) {
                throw new RuntimeException('Fake Telegram received an unexpected method or endpoint.');
            }
            file_put_contents($this->telegramPath, json_encode([
                'url' => $url,
                'method' => strtoupper($method),
                'body' => $payload,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND | LOCK_EX);
            return new HttpResponse(200, json_encode([
                'ok' => true,
                'result' => ['message_id' => 9001],
            ], JSON_THROW_ON_ERROR));
        }
        if (str_starts_with($url, 'https://e2e.api.invalid') && strtoupper($method) === 'GET') {
            $clock = json_decode((string) file_get_contents($this->clockPath), true, 16, JSON_THROW_ON_ERROR);
            $rounds = json_decode((string) file_get_contents($this->roundsPath), true, 16, JSON_THROW_ON_ERROR);
            if (!is_array($rounds)) {
                throw new RuntimeException('E2E API fixture must be a JSON list.');
            }
            $state = $this->readJson($this->statePath);
            $state['api_calls'] = ($state['api_calls'] ?? 0) + 1;
            if ((int) ($state['api_503_remaining'] ?? 0) > 0) {
                $state['api_503_remaining']--;
                $this->writeState($state);
                return new HttpResponse(503, '{"error":"controlled E2E source outage"}');
            }
            $this->writeState($state);
            return $this->json(200, array_values(array_filter($rounds, static function (array $round) use ($clock): bool {
                $timestamp = strtotime((string) ($round['data']['settledAt'] ?? $round['settled_at'] ?? $round['timestamp'] ?? $round['created_at'] ?? ''));
                return $timestamp !== false && $timestamp <= strtotime((string) ($clock['now'] ?? ''));
            })));
        }
        $parts = parse_url($url);
        $path = is_array($parts) ? ($parts['path'] ?? '') : '';
        parse_str(is_array($parts) ? ($parts['query'] ?? '') : '', $query);

        if (str_contains($path, '/rest/v1/')) {
            if (preg_match('~/rpc/([^/]+)$~', $path, $match) === 1) {
                return $this->rpc(
                    $this->readJson($this->statePath),
                    strtoupper($method),
                    $query,
                    $body,
                    $match[1]
                );
            }
            return $this->postgrest(strtoupper($method), basename($path), $query, $body, $headers);
        }
        if (str_contains($url, 'api.telegram.org/bote2e-token/')) {
            throw new RuntimeException('E2E Telegram delivery escaped the isolated endpoint.');
        }
        throw new RuntimeException('E2E fake transport rejected an unexpected URL: ' . $path);
    }

    private function postgrest(string $method, string $table, array $query, ?string $body, array $headers): HttpResponse
    {
        $state = $this->readJson($this->statePath);
        if ($method === 'GET') {
            $rows = $table === 'corvo_cycle_state'
                ? ($state['cycle_state'] === null ? [] : [$state['cycle_state']])
                : ($state[$this->stateKey($table)] ?? []);
            $rows = array_values(array_filter($rows, fn (array $row): bool => $this->matches($row, $query)));
            $order = (string) ($query['order'] ?? '');
            if ($order !== '') {
                $criteria = explode(',', $order);
                usort($rows, static function (array $a, array $b) use ($criteria): int {
                    foreach ($criteria as $criterion) {
                        [$column, $direction] = array_pad(explode('.', trim($criterion), 2), 2, 'asc');
                        $comparison = ($a[$column] ?? '') <=> ($b[$column] ?? '');
                        if ($comparison !== 0) {
                            return $comparison * (strtolower($direction) === 'desc' ? -1 : 1);
                        }
                    }
                    return 0;
                });
            }
            $rows = array_slice($rows, 0, (int) ($query['limit'] ?? 10000));

            $select = (string) ($query['select'] ?? '');

            if (str_contains($select, 'last_processed_round_id:metrics->state->last_processed_round_id')) {
                $rows = array_map(static function (array $row): array {
                    $state = $row['metrics']['state'] ?? [];

                    return [
                        'simulation_id' => $row['simulation_id'] ?? null,
                        'created_at' => $row['created_at'] ?? null,
                        'last_processed_round_id' => $state['last_processed_round_id'] ?? null,
                        'last_settled_at' => $state['last_settled_at'] ?? null,
                        'last_events' => $state['last_events'] ?? null,
                        'pending' => $state['pending'] ?? null,
                        'decision_unverifiable' => $state['decision_unverifiable'] ?? null,
                    ];
                }, $rows);
            }

            return $this->json(200, $rows);
        }

        $input = $this->decodeBody($body);
        $items = array_is_list($input) ? $input : [$input];
        if ($table === 'corvo_cycle_state' && $method === 'POST') {
            $state['cycle_state'] = $input;
            $this->writeState($state);
            return $this->json(201, [$input]);
        }
        $key = $this->stateKey($table);
        $state[$key] ??= [];
        if ($method === 'POST') {
            $inserted = [];
            foreach ($items as $item) {
                $conflict = match ($table) {
                    'roulette_rounds' => 'round_id',
                    'simulation_runs' => 'simulation_id',
                    'daily_cycle_reports' => 'report_date',
                    default => null,
                };
                $index = null;
                if ($conflict !== null) {
                    foreach ($state[$key] as $i => $existing) {
                        if (($existing[$conflict] ?? null) === ($item[$conflict] ?? null)) {
                            $index = $i;
                            break;
                        }
                    }
                }
                if ($index === null) {
                    $state[$key][] = $item;
                    $inserted[] = $item;
                } elseif (str_contains(strtolower((string) ($headers['Prefer'] ?? '')), 'resolution=merge-duplicates')) {
                    $state[$key][$index] = array_merge($state[$key][$index], $item);
                    $inserted[] = $state[$key][$index];
                }
            }
            $this->writeState($state);
            return $this->json(201, $inserted);
        }
        if ($method === 'PATCH') {
            $updated = [];
            if ($table === 'corvo_cycle_state' && is_array($state['cycle_state'])
                && $this->matches($state['cycle_state'], $query)) {
                $state['cycle_state'] = array_merge($state['cycle_state'], $input);
                $updated[] = $state['cycle_state'];
            }
            foreach ($state[$key] as &$row) {
                if ($this->matches($row, $query)) {
                    $row = array_merge($row, $input);
                    $updated[] = $row;
                }
            }
            unset($row);
            $this->writeState($state);
            return $this->json(200, $updated);
        }
        throw new RuntimeException('Unsupported E2E PostgREST operation.');
    }

    private function rpc(array $state, string $method, array $query, ?string $body, string $function): HttpResponse
    {
        $payload = $this->decodeBody($body);
        if ($function === 'corvo_close_daily_report' && array_is_list($payload) && isset($payload[0]) && is_array($payload[0])) {
            $payload = $payload[0] ?? [];
        }
        if ($method !== 'POST') {
            throw new RuntimeException('E2E RPC must use POST.');
        }
        if ($function === 'corvo_close_daily_report') {
            $date = (string) ($payload['p_report_date'] ?? '');
            $tableId = (string) ($payload['p_table_id'] ?? '');
            foreach ($state['daily_cycle_reports'] as $report) {
                if (($report['table_id'] ?? null) === $tableId
                    && ($report['report_date'] ?? null) === $date) {
                    return $this->json(200, [$report]);
                }
            }

            $report = [
                'table_id' => $tableId,
                'report_date' => $date,
                'timezone' => $payload['p_timezone'] ?? null,
                'counts' => $payload['p_counts'] ?? new \stdClass(),
                'resolved' => $payload['p_resolved'] ?? 0,
                'hit_rate' => $payload['p_hit_rate'] ?? null,
                'pending_at_close' => $payload['p_pending_at_close'] ?? [],
                'delivery_state' => 'PENDING',
                'claim_token' => null,
                'telegram_message_id' => null,
            ];
            $state['daily_cycle_reports'][] = $report;
            $this->writeState($state);
            return $this->json(200, [$report]);
        }
        if ($function === 'corvo_claim_daily_report') {
            $date = $payload['p_report_date'] ?? '';
            foreach ($state['daily_cycle_reports'] as &$report) {
                if (($report['table_id'] ?? null) === ($payload['p_table_id'] ?? null)
                    && $report['report_date'] === $date) {
                    if (in_array($report['delivery_state'], ['PENDING', 'FAILED'], true)) {
                        $report['delivery_state'] = 'SENDING';
                        $this->writeState($state);
                        unset($report);
                        return $this->json(200, true);
                    }
                    unset($report);
                    return $this->json(200, false);
                }
            }
            unset($report);
            return $this->json(200, false);
        }
        if ($function === 'corvo_finish_daily_report') {
            foreach ($state['daily_cycle_reports'] as &$report) {
                if (($report['table_id'] ?? null) === ($payload['p_table_id'] ?? null)
                    && ($report['report_date'] ?? null) === ($payload['p_report_date'] ?? null)
                    && ($report['delivery_state'] ?? null) === 'SENDING') {
                    $report['delivery_state'] = $payload['p_delivery_state'] ?? 'SENT';
                    $this->writeState($state);
                    unset($report);
                    return $this->json(200, true);
                }
            }
            unset($report);
            return $this->json(200, false);
        }
        throw new RuntimeException('Unexpected E2E RPC function.');
    }

    private function matches(array $row, array $query): bool
    {
        foreach ($query as $column => $filter) {
            if (in_array($column, ['select', 'order', 'limit', 'on_conflict'], true)) {
                continue;
            }
            if ($column === 'and') {
                $conditions = explode(',', trim((string) $filter, '()'));
                foreach ($conditions as $condition) {
                    if (!preg_match('/^metrics->>([A-Za-z0-9_]+)\.(gte|gt|lte|lt|eq)\.(.+)$/', $condition, $parts)) {
                        return false;
                    }
                    $actual = $row['metrics'][$parts[1]] ?? null;
                    $operator = $parts[2];
                    $expected = $parts[3];
                    $matches = match ($operator) {
                        'gte' => $actual !== null && $actual >= $expected,
                        'gt' => $actual !== null && $actual > $expected,
                        'lte' => $actual !== null && $actual <= $expected,
                        'lt' => $actual !== null && $actual < $expected,
                        'eq' => (string) $actual === $expected,
                    };
                    if (!$matches) return false;
                }
                continue;
            }
            if (str_starts_with($column, 'metrics->>')) {
                $actual = $row['metrics'][substr($column, strlen('metrics->>'))] ?? null;
            } elseif (str_starts_with($column, 'metrics->')) {
                $actual = $row['metrics'][trim(substr($column, strlen('metrics->')), '"')] ?? null;
            } else {
                $actual = $row[$column] ?? null;
            }
            $filter = (string) $filter;
            if (str_starts_with($filter, 'eq.')) {
                if ((string) $actual !== substr($filter, 3)) return false;
            } elseif (str_starts_with($filter, 'in.(')) {
                $values = explode(',', trim(substr($filter, 4), '()'));
                if (!in_array((string) $actual, $values, true)) return false;
            } elseif (str_starts_with($filter, 'lt.')) {
                if (!($actual < substr($filter, 3))) return false;
            } elseif (str_starts_with($filter, 'lte.')) {
                if (!($actual <= substr($filter, 4))) return false;
            } elseif (str_starts_with($filter, 'gt.')) {
                if (!($actual > substr($filter, 3))) return false;
            } elseif (str_starts_with($filter, 'gte.')) {
                if (!($actual >= substr($filter, 4))) return false;
            }
        }
        return true;
    }

    private function stateKey(string $table): string
    {
        return match ($table) {
            'roulette_rounds' => 'rounds',
            'simulation_runs' => 'runs',
            'daily_cycle_reports' => 'daily_cycle_reports',
            'corvo_cycle_state' => 'cycle_state',
            default => throw new RuntimeException('Unexpected E2E table: ' . $table),
        };
    }

    private function decodeBody(?string $body): array
    {
        if ($body === null || $body === '') return [];
        $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) throw new RuntimeException('Expected JSON object/array in E2E request.');
        return $decoded;
    }

    private function readJson(string $path): array
    {
        $data = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($data)) throw new RuntimeException('Invalid E2E state JSON.');
        return $data;
    }

    private function writeState(array $state): void
    {
        $temp = $this->statePath . '.tmp';
        file_put_contents($temp, json_encode($state, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), LOCK_EX);
        if (!rename($temp, $this->statePath)) throw new RuntimeException('Unable to atomically persist E2E state.');
    }

    private function json(int $status, mixed $value): HttpResponse
    {
        return new HttpResponse($status, json_encode($value, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), [
            'content-type' => 'application/json',
        ]);
    }
}
