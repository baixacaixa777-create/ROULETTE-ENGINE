<?php

declare(strict_types=1);

namespace RouletteEngine\Roulette\Statistics;

use DateTimeImmutable;
use RouletteEngine\Roulette\Domain\Round;

/**
 * Pure transitions for one non-overlapping virtual cycle with independent modes.
 * The repository must confirm the decision before any subsequent result is settled.
 */
final class OperationalCycle
{
    /** @return array{state:array<string,mixed>,events:list<array<string,mixed>>} */
    public function advance(array $state, Round $round, ?array $selection, bool $gapDetected = false): array
    {
        $state = self::normalize($state);
        if ($state['last_processed_round_id'] === $round->roundId) {
            return ['state' => $state, 'events' => []];
        }
        if (is_string($state['last_settled_at'])
            && ($round->settledAt < new DateTimeImmutable($state['last_settled_at'])
                || ($round->settledAt == new DateTimeImmutable($state['last_settled_at'])
                    && strcmp($round->roundId, (string) $state['last_processed_round_id']) <= 0))) {
            throw new \InvalidArgumentException('Operational rounds must advance in chronological order.');
        }
        $events = [];
        $pending = $state['pending'];
        if (is_array($pending)) {
            $recordedAt = $pending['recorded_at'] ?? null;
            $verified = false;
            if (is_string($recordedAt)) {
                try {
                    $verified = new DateTimeImmutable($recordedAt) < $round->settledAt;
                } catch (\Exception) {
                    $verified = false;
                }
            }
            if ($gapDetected || !$verified) {
                $events[] = [
                    'type' => $gapDetected ? 'gap_reset' : 'unverified_reset',
                    'round' => $round,
                    'pending' => $pending,
                ];
                $state['pending'] = null;
                $pending = null;
            }
        }

        if (is_array($pending)) {
            foreach ($pending['modes'] as $modeId => $mode) {
                if (!in_array($mode['stage'], ['awaiting_direct', 'awaiting_g1'], true)) {
                    continue;
                }
                $columns = $mode['columns'];
                $hit = $round->columnNo !== null && in_array($round->columnNo, $columns, true);
                $retry = $mode['stage'] === 'awaiting_g1';
                $stake = count($columns) * ($retry ? 2 : 1);
                $net = ($hit ? 3 * ($retry ? 2 : 1) : 0) - $stake;
                $totals = &$state['mode_totals'][$modeId];
                $totals['stake_units'] += $stake;
                $totals['net_units'] += $net;
                $event = [
                    'round' => $round,
                    'mode_id' => $modeId,
                    'strategy_id' => $mode['strategy_id'],
                    'columns' => $columns,
                    'net_units' => $net,
                    'stake_units' => $stake,
                ];
                if (!$retry && $hit) {
                    $totals['wins_direct']++;
                    $totals['streak']++;
                    $pending['modes'][$modeId]['stage'] = 'resolved';
                    $events[] = ['type' => 'direct'] + $event + ['streak' => $totals['streak']];
                } elseif (!$retry) {
                    $totals['direct_losses']++;
                    $pending['modes'][$modeId]['stage'] = 'awaiting_g1';
                    $events[] = ['type' => 'g1_pending'] + $event;
                } elseif ($hit) {
                    $totals['wins_g1']++;
                    $totals['streak']++;
                    $pending['modes'][$modeId]['stage'] = 'resolved';
                    $events[] = ['type' => 'g1'] + $event + ['streak' => $totals['streak']];
                } else {
                    $totals['losses']++;
                    $totals['streak'] = 0;
                    $pending['modes'][$modeId]['stage'] = 'resolved';
                    $events[] = ['type' => 'red'] + $event;
                }
                unset($totals);
            }
            $stillPending = array_filter(
                $pending['modes'],
                static fn (array $mode): bool => $mode['stage'] !== 'resolved'
            );
            if ($stillPending === []) {
                $state['pending'] = null;
                if (in_array('red', array_column($events, 'type'), true)) {
                    $events[] = ['type' => 'cycle_report', 'round' => $round];
                }
            } else {
                $pending['stage'] = 'awaiting_g1';
                // A retry is a new decision; it must be persisted before its own result.
                $pending['recorded_at'] = null;
                $state['pending'] = $pending;
            }
        }

        $double = $state['mode_totals']['modo_duplo'];
        foreach (['wins_direct', 'wins_g1', 'losses', 'streak'] as $key) {
            $state[$key] = $double[$key];
        }
        // Old snapshots may contain a cooldown: it is deliberately not carried forward.
        $state['cooldown_rounds'] = 0;
        if ($selection !== null && isset($selection['modes'])) {
            $selection['based_on_round_id'] = $round->roundId;
            $state['last_analysis'] = self::compactAnalysis($selection);
        }
        if ($state['pending'] === null && $selection !== null) {
            $modes = self::selectedModes($selection);
            if ($modes !== []) {
                $state['pending'] = [
                    'based_on_round_id' => $round->roundId,
                    'based_on_number' => $round->number,
                    'risk_columns' => $modes['modo_risco']['columns'] ?? [],
                    'double_columns' => $modes['modo_duplo']['columns'] ?? [],
                    'modes' => $modes,
                    'stage' => 'awaiting_direct',
                    'recorded_at' => null,
                    'classification' => 'experimental_virtual',
                ];
                $events[] = ['type' => 'projection', 'round' => $round, 'pending' => $state['pending']];
            }
        }
        $state['last_processed_round_id'] = $round->roundId;
        $state['last_settled_at'] = $round->settledAt->format('Y-m-d\TH:i:s.uP');
        $state['last_result'] = ['number' => $round->number, 'column' => $round->columnNo];
        $state['last_events'] = array_map(static function (array $event): array {
            if (($event['round'] ?? null) instanceof Round) {
                $event['round_id'] = $event['round']->roundId;
                $event['number'] = $event['round']->number;
                $event['column'] = $event['round']->columnNo;
                unset($event['round']);
            }
            if (is_array($event['pending'] ?? null)) {
                $event['pending'] = self::compactPending($event['pending']);
            }
            return $event;
        }, $events);
        return ['state' => $state, 'events' => $events];
    }

    /** Keep comparison metrics for every candidate without storing duplicated backtest records. */
    private static function compactAnalysis(array $analysis): array
    {
        $directKeys = array_flip([
            'trials', 'hits', 'losses', 'hit_rate', 'hit_rate_ci95', 'roi',
            'roi_ci95_approx', 'max_drawdown_units',
        ]);
        $g1Keys = array_flip([
            'cycles', 'direct_hits', 'direct_losses', 'g1_retries', 'g1_hits', 'full_losses',
            'unresolved', 'unresolved_g1_losses_at_sample_end', 'roi', 'roi_ci95_approx', 'max_drawdown_units',
        ]);
        foreach ($analysis['rankings'] ?? [] as $modeId => $candidates) {
            foreach ($candidates as $index => $candidate) {
                $summary = [
                    'strategy_id' => $candidate['strategy_id'],
                    'mode_id' => $candidate['mode_id'],
                    'columns' => $candidate['columns'],
                    'score' => $candidate['score'],
                    'statistical_gate' => array_intersect_key($candidate['statistical_gate'], array_flip([
                        'passed', 'trials', 'hits', 'adjusted_hit_rate_interval',
                        'break_even_hit_rate', 'minimum_trials', 'advantage_certified',
                    ])),
                ];
                foreach (['historical', 'recent'] as $period) {
                    $summary[$period] = [
                        'direct' => array_intersect_key($candidate[$period]['direct'], $directKeys),
                        'g1' => array_intersect_key($candidate[$period]['g1'], $g1Keys),
                    ];
                    if ($period === 'recent') {
                        $summary[$period]['rounds'] = $candidate[$period]['rounds'];
                    }
                }
                $analysis['rankings'][$modeId][$index] = $summary;
            }
        }
        return $analysis;
    }

    /** @return array<string,mixed> */
    private static function compactPending(array $pending): array
    {
        $result = array_intersect_key($pending, array_flip([
            'based_on_round_id', 'based_on_number', 'risk_columns', 'double_columns',
            'stage', 'recorded_at', 'classification',
        ]));
        $result['modes'] = [];
        foreach ($pending['modes'] ?? [] as $modeId => $mode) {
            $result['modes'][$modeId] = array_intersect_key($mode, array_flip(['strategy_id', 'columns', 'stage']));
        }
        return $result;
    }

    /** @return array<string,array<string,mixed>> */
    private static function selectedModes(array $selection): array
    {
        $result = [];
        foreach (['modo_risco' => 1, 'modo_duplo' => 2] as $modeId => $size) {
            $candidate = isset($selection['modes']) ? ($selection['modes'][$modeId] ?? null) : null;
            $columns = is_array($candidate) ? ($candidate['columns'] ?? null)
                : (array_is_list($selection) ? array_slice($selection, 0, $size) : null);
            if (!is_array($columns) || count($columns) !== $size
                || count(array_unique($columns)) !== $size
                || array_filter($columns, static fn (mixed $column): bool => !in_array($column, [1, 2, 3], true)) !== []) {
                continue;
            }
            $result[$modeId] = [
                'columns' => array_values($columns),
                'strategy_id' => is_array($candidate) ? (string) ($candidate['strategy_id'] ?? 'unknown') : 'legacy',
                'statistical_gate' => is_array($candidate) ? ($candidate['statistical_gate'] ?? null) : null,
                'historical' => is_array($candidate) ? ($candidate['historical'] ?? null) : null,
                'recent' => is_array($candidate) ? ($candidate['recent'] ?? null) : null,
                'stage' => 'awaiting_direct',
            ];
        }
        return $result;
    }

    public static function empty(): array
    {
        return [
            'last_processed_round_id' => null,
            'last_settled_at' => null,
            'last_result' => null,
            'last_analysis' => null,
            'last_events' => [],
            'pending' => null,
            'wins_direct' => 0,
            'wins_g1' => 0,
            'losses' => 0,
            'streak' => 0,
            'cooldown_rounds' => 0,
            'mode_totals' => [],
            'legacy_totals' => null,
        ];
    }

    private static function normalize(array $state): array
    {
        $state += self::empty();
        foreach (['wins_direct', 'wins_g1', 'losses', 'streak', 'cooldown_rounds'] as $counter) {
            $state[$counter] = max(0, (int) $state[$counter]);
        }
        if (!isset($state['mode_totals']['modo_duplo'])
            && $state['legacy_totals'] === null
            && $state['wins_direct'] + $state['wins_g1'] + $state['losses'] > 0) {
            $state['legacy_totals'] = [
                'wins_direct' => $state['wins_direct'],
                'wins_g1' => $state['wins_g1'],
                'losses' => $state['losses'],
                'streak' => $state['streak'],
                'verification' => 'legacy_without_prospective_confirmation',
            ];
        }
        foreach (['modo_risco', 'modo_duplo'] as $modeId) {
            $defaults = [
                'wins_direct' => 0, 'wins_g1' => 0, 'direct_losses' => 0,
                'losses' => 0, 'streak' => 0, 'stake_units' => 0, 'net_units' => 0,
                'financial_totals_scope' => $state['legacy_totals'] === null
                    ? 'all_recorded' : 'since_adaptive_upgrade',
            ];
            if ($modeId === 'modo_duplo' && !isset($state['mode_totals'][$modeId])) {
                foreach (['wins_direct', 'wins_g1', 'losses'] as $key) {
                    $defaults[$key] = $state[$key];
                }
                // Each resolved legacy G1 or RED necessarily had one direct loss.
                $defaults['direct_losses'] = $state['wins_g1'] + $state['losses'];
            }
            $state['mode_totals'][$modeId] = ($state['mode_totals'][$modeId] ?? []) + $defaults;
        }
        // Legacy pending entries lack a verifiable write-confirmation timestamp and are
        // abandoned on the next result instead of fabricating a retrospective decision.
        if (is_array($state['pending']) && !isset($state['pending']['modes'])) {
            $state['pending']['recorded_at'] = null;
        }
        if (is_array($state['pending'])
            && !is_int($state['pending']['based_on_number'] ?? null)
            && is_int($state['last_result']['number'] ?? null)) {
            $state['pending']['based_on_number'] = $state['last_result']['number'];
        }
        return $state;
    }
}
