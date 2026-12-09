<?php

declare(strict_types=1);

namespace RouletteEngine\Roulette\Statistics;

use DateTimeImmutable;
use RouletteEngine\Roulette\Domain\Round;

/**
 * Pure transitions for one non-overlapping virtual double-column cycle.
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
        if (is_array($pending) && is_array($pending['modes'] ?? null)) {
            $oldRisk = $pending['modes']['modo_risco'] ?? null;
            $double = $pending['modes']['modo_duplo'] ?? null;
            if (is_array($oldRisk)) {
                $events[] = [
                    'type' => 'risk_cycle_retired',
                    'round' => $round,
                    'prior_stage' => $oldRisk['stage'] ?? null,
                    'based_on_round_id' => $pending['based_on_round_id'] ?? null,
                ];
            }
            if (!is_array($double) || ($double['stage'] ?? null) === 'resolved') {
                // Historical risk-only work is not settled as a double-mode result.
                $state['pending'] = null;
                $pending = null;
            } else {
                if (!in_array($double['stage'] ?? null, ['awaiting_direct', 'awaiting_g1'], true)) {
                    throw new \RuntimeException('Persisted double-mode cycle stage is invalid.');
                }
                if (!self::validDoubleColumns($double['columns'] ?? null)) {
                    throw new \RuntimeException('Persisted double-mode selection is invalid.');
                }
                unset($pending['risk_columns'], $pending['modes']['modo_risco']);
                $state['pending'] = $pending;
            }
        }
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
                // A prior streak cannot be carried across an outcome whose
                // continuity is unknown; do not count the unknown as a loss.
                $state['mode_totals']['modo_duplo']['streak'] = 0;
                $state['wins_direct'] = $state['mode_totals']['modo_duplo']['wins_direct'];
                $state['wins_g1'] = $state['mode_totals']['modo_duplo']['wins_g1'];
                $state['losses'] = $state['mode_totals']['modo_duplo']['losses'];
                $state['streak'] = 0;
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
                    $streakBeforeRed = (int) $totals['streak'];
                    $totals['losses']++;
                    $totals['streak'] = 0;
                    $pending['modes'][$modeId]['stage'] = 'resolved';
                    $events[] = ['type' => 'red', 'red_streak_snapshot' => $streakBeforeRed] + $event;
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
                    $red = array_values(array_filter($events, static fn (array $event): bool => $event['type'] === 'red'))[0] ?? [];
                    $events[] = ['type' => 'cycle_report', 'round' => $round,
                        'red_streak_snapshot' => (int) ($red['red_streak_snapshot'] ?? 0)];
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
            'based_on_round_id', 'based_on_number', 'double_columns',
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
        $candidate = isset($selection['modes']) ? ($selection['modes']['modo_duplo'] ?? null) : null;
        $columns = is_array($candidate) ? ($candidate['columns'] ?? null)
            : (array_is_list($selection) ? array_slice($selection, 0, 2) : null);
        if (!self::validDoubleColumns($columns)) {
            return [];
        }
        return ['modo_duplo' => [
            'columns' => array_values($columns),
            'strategy_id' => is_array($candidate) ? (string) ($candidate['strategy_id'] ?? 'unknown') : 'legacy',
            'statistical_gate' => is_array($candidate) ? ($candidate['statistical_gate'] ?? null) : null,
            'historical' => is_array($candidate) ? ($candidate['historical'] ?? null) : null,
            'recent' => is_array($candidate) ? ($candidate['recent'] ?? null) : null,
            'stage' => 'awaiting_direct',
        ]];
    }

    private static function validDoubleColumns(mixed $columns): bool
    {
        if (!is_array($columns) || count($columns) !== 2) {
            return false;
        }
        $values = array_values($columns);
        return in_array($values[0], [1, 2, 3], true)
            && in_array($values[1], [1, 2, 3], true)
            && $values[0] !== $values[1];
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
            'v31_milestone' => null,
        ];
    }

    /**
     * Apply the one-time V3.1 baseline milestone.
     * Preserves cursor/history position and pending hypothesis, but resets counters to zero
     * and snapshots previous totals as auditable legacy. Idempotent.
     *
     * @param array<string,mixed> $state
     * @return array{state:array<string,mixed>,applied:bool}
     */
    public static function applyInitialMilestone(array $state, string $appliedAt, ?string $deploymentId = null): array
    {
        $state = self::normalize($state);
        if (is_array($state['v31_milestone'] ?? null)) {
            return ['state' => $state, 'applied' => false];
        }

        $legacy = [
            'wins_direct' => (int) $state['wins_direct'],
            'wins_g1' => (int) $state['wins_g1'],
            'losses' => (int) $state['losses'],
            'streak' => (int) $state['streak'],
            'captured_at' => $appliedAt,
            'verification' => 'legacy_totals_consolidated_at_v31_milestone',
        ];

        // Preserve legacy only as an audit marker. Active counters start at zero from the
        // milestone onward so V3.1 daily/cycle reports reflect only the new window.
        // No double subtraction: legacy lives only in legacy_totals; active counters/mode_totals are zeroed.
        $state['legacy_totals'] = $legacy;
        $state['wins_direct'] = 0;
        $state['wins_g1'] = 0;
        $state['losses'] = 0;
        $state['streak'] = 0;
        $state['mode_totals']['modo_duplo'] = [
            'wins_direct' => 0,
            'wins_g1' => 0,
            'direct_losses' => 0,
            'losses' => 0,
            'streak' => 0,
            'stake_units' => 0,
            'net_units' => 0,
            'financial_totals_scope' => 'since_v31_milestone',
        ];
        $state['v31_milestone'] = [
            'version' => 'v3.1',
            'applied_at' => $appliedAt,
            'deployment_id' => $deploymentId,
            'scope' => 'daily_counters_since_milestone',
            'history_preserved' => true,
            'partial_initial_period' => true,
            'counts_reset_to_zero' => true,
        ];
        $state['last_events'] = array_values(array_merge(
            is_array($state['last_events'] ?? null) ? $state['last_events'] : [],
            [['type' => 'v31_milestone_applied', 'applied_at' => $appliedAt]]
        ));

        return ['state' => $state, 'applied' => true];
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
        $defaults = [
            'wins_direct' => 0, 'wins_g1' => 0, 'direct_losses' => 0,
            'losses' => 0, 'streak' => 0, 'stake_units' => 0, 'net_units' => 0,
            'financial_totals_scope' => $state['legacy_totals'] === null
                ? 'all_recorded' : 'since_v31_milestone',
        ];
        if (!isset($state['mode_totals']['modo_duplo'])) {
            foreach (['wins_direct', 'wins_g1', 'losses'] as $key) {
                $defaults[$key] = $state[$key];
            }
            // Each resolved legacy G1 or RED necessarily had one direct loss.
            $defaults['direct_losses'] = $state['wins_g1'] + $state['losses'];
        }
        $state['mode_totals']['modo_duplo'] = ($state['mode_totals']['modo_duplo'] ?? []) + $defaults;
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
