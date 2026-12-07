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

    /**
     * First persist the decisions, then checkpoint them with a timestamp captured only
     * after the decision write was acknowledged. A missing/late acknowledgement makes
     * a later outcome unverifiable rather than an invented prospective result.
     *
     * @return array<string,mixed> The acknowledged state.
     */
    public function append(string $roundId, array $state, DateTimeImmutable $settledAt): array
    {
        $simulationId = hash('sha256', 'corvo-cycle:' . $this->tableId . ':' . $roundId);
        $candidate = [[
            'simulation_id' => bin2hex(random_bytes(32)),
            'table_id' => $this->tableId,
            'created_at' => (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.u\Z'),
            'mode' => 'virtual_only',
            'records' => [],
            'metrics' => [
                'evaluation_type' => 'corvo_cycle_decision',
                'round_id' => $roundId,
                'based_on_settled_at' => $settledAt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z'),
                'state' => self::decisionRecord($state, $roundId),
            ],
        ]];
        try {
            $candidateBody = json_encode($candidate, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } catch (JsonException $exception) {
            throw new RuntimeException('Could not encode operational-cycle decision.', 0, $exception);
        }
        $this->http->request('POST', $this->endpoint, $this->headers() + [
            'Content-Type' => 'application/json',
            'Prefer' => 'return=minimal',
        ], $candidateBody);

        $acknowledgedAt = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        if (is_array($state['pending'] ?? null)) {
            $state['pending']['recorded_at'] = $acknowledgedAt->format('Y-m-d\TH:i:s.u\Z');
        }
        $row = [[
            'simulation_id' => $simulationId,
            'table_id' => $this->tableId,
            'created_at' => $acknowledgedAt->format('Y-m-d\TH:i:s.u\Z'),
            'mode' => 'virtual_only',
            'records' => [],
            'metrics' => [
                'evaluation_type' => 'corvo_operational_cycle',
                'round_id' => $roundId,
                'based_on_settled_at' => $settledAt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z'),
                'decision_acknowledged_at' => $acknowledgedAt->format('Y-m-d\TH:i:s.u\Z'),
                'state' => $state,
            ],
        ]];
        try {
            $body = json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } catch (JsonException $exception) {
            throw new RuntimeException('Could not encode operational-cycle state.', 0, $exception);
        }
        $query = http_build_query(['on_conflict' => 'simulation_id'], '', '&', PHP_QUERY_RFC3986);
        $response = $this->http->request('POST', $this->endpoint . '?' . $query, $this->headers() + [
            'Content-Type' => 'application/json',
            'Prefer' => 'resolution=ignore-duplicates,return=representation',
        ], $body);
        try {
            $inserted = json_decode($response->body, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('Supabase returned invalid cycle checkpoint confirmation.', 0, $exception);
        }
        if (!is_array($inserted) || count($inserted) !== 1
            || ($inserted[0]['simulation_id'] ?? null) !== $simulationId) {
            throw new RuntimeException('Cycle checkpoint already exists or was not confirmed.');
        }
        return $state;
    }

    /**
     * Keep the prospective audit compact: persist every hypothesis/mode decision
     * and the actual pending stages without duplicating the full metrics snapshot.
     */
    private static function decisionRecord(array $state, string $roundId): array
    {
        $pending = $state['pending'] ?? null;
        if (is_array($pending)) {
            $modes = [];
            foreach ($pending['modes'] ?? [] as $modeId => $mode) {
                $modes[$modeId] = [
                    'strategy_id' => $mode['strategy_id'],
                    'columns' => $mode['columns'],
                    'stage' => $mode['stage'],
                ];
            }
            $pending = [
                'based_on_round_id' => $pending['based_on_round_id'],
                'based_on_number' => $pending['based_on_number'],
                'risk_columns' => $pending['risk_columns'],
                'double_columns' => $pending['double_columns'],
                'modes' => $modes,
                'stage' => $pending['stage'],
                'recorded_at' => null,
                'classification' => $pending['classification'],
            ];
        }
        $analysis = $state['last_analysis'] ?? null;
        $decisions = [];
        if (is_array($analysis) && ($analysis['based_on_round_id'] ?? null) === $roundId) {
            foreach ($analysis['rankings'] ?? [] as $modeId => $rankings) {
                foreach ($rankings as $candidate) {
                    $decisions[$modeId][] = [
                        'strategy_id' => $candidate['strategy_id'],
                        'columns' => $candidate['columns'],
                        'score' => $candidate['score'],
                        'statistical_gate_passed' => $candidate['statistical_gate']['passed'],
                    ];
                }
            }
        }
        return [
            'last_processed_round_id' => $state['last_processed_round_id'] ?? null,
            'last_settled_at' => $state['last_settled_at'] ?? null,
            'pending' => $pending,
            'hypothesis_decisions' => $decisions,
        ];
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
