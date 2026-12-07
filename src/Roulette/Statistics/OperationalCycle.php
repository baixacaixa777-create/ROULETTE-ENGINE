<?php

declare(strict_types=1);

namespace RouletteEngine\Roulette\Statistics;

use RouletteEngine\Roulette\Domain\Round;

/**
 * Pure transition logic for a persisted two-step virtual column cycle.
 */
final class OperationalCycle
{
    /** @return array{state:array<string,mixed>,events:list<array<string,mixed>>} */
    public function advance(array $state, Round $round, ?array $rankedColumns, bool $gapDetected = false): array
    {
        $state = self::normalize($state);
        $events = [];
        $pending = $state['pending'];
        $column = $round->columnNo;
        $canProject = true;

        if (!is_array($pending) && $state['cooldown_rounds'] > 0) {
            $state['cooldown_rounds']--;
            $canProject = false;
            $events[] = ['type' => 'cooldown', 'round' => $round, 'remaining_rounds' => $state['cooldown_rounds']];
        }

        if ($gapDetected && is_array($pending)) {
            $state['pending'] = null;
            $events[] = ['type' => 'gap_reset', 'round' => $round];
            $pending = null;
        }

        if (is_array($pending) && $round->roundId !== ($pending['based_on_round_id'] ?? null)) {
            $risk = $pending['risk_columns'];
            $coveredColumns = $pending['double_columns'] ?? $risk;
            if ($pending['stage'] === 'awaiting_direct') {
                if ($column !== null && in_array($column, $coveredColumns, true)) {
                    $state['wins_direct']++;
                    $state['streak']++;
                    $events[] = ['type' => 'direct', 'round' => $round];
                    $state['pending'] = null;
                } else {
                    $state['pending']['stage'] = 'awaiting_g1';
                    $canProject = false;
                    $events[] = ['type' => 'g1_pending', 'round' => $round, 'pending' => $state['pending']];
                }
            } elseif ($column !== null && in_array($column, $coveredColumns, true)) {
                $state['wins_g1']++;
                $state['streak']++;
                $state['cooldown_rounds'] = 2;
                $canProject = false;
                $events[] = ['type' => 'g1', 'round' => $round];
                $state['pending'] = null;
            } else {
                $state['losses']++;
                $state['streak'] = 0;
                $state['cooldown_rounds'] = 0;
                $events[] = ['type' => 'red', 'round' => $round];
                $events[] = ['type' => 'cycle_report'];
                $state['pending'] = null;
            }
        }

        $valid = $canProject && is_array($rankedColumns)
            ? array_values(array_filter($rankedColumns, static fn (mixed $item): bool => in_array($item, [1, 2, 3], true)))
            : [];
        $valid = array_values(array_unique($valid));
        if ($canProject) {
            $state['pending'] = $valid === [] ? null : [
                'based_on_round_id' => $round->roundId,
                'based_on_number' => $round->number,
                'risk_columns' => [$valid[0]],
                'double_columns' => array_slice($valid, 0, 2),
                'stage' => 'awaiting_direct',
            ];
        }
        $state['last_processed_round_id'] = $round->roundId;
        $state['last_settled_at'] = $round->settledAt->format('Y-m-d\TH:i:s.uP');
        $state['last_result'] = ['number' => $round->number, 'column' => $column];

        if ($canProject && $state['pending'] !== null) {
            $events[] = ['type' => 'projection', 'round' => $round, 'pending' => $state['pending']];
        }
        return ['state' => $state, 'events' => $events];
    }

    public static function empty(): array
    {
        return [
            'last_processed_round_id' => null,
            'last_settled_at' => null,
            'last_result' => null,
            'pending' => null,
            'wins_direct' => 0,
            'wins_g1' => 0,
            'losses' => 0,
            'streak' => 0,
            'cooldown_rounds' => 0,
        ];
    }

    private static function normalize(array $state): array
    {
        $empty = self::empty();
        foreach ($empty as $key => $default) {
            if (!array_key_exists($key, $state)) {
                $state[$key] = $default;
            }
        }
        foreach (['wins_direct', 'wins_g1', 'losses', 'streak', 'cooldown_rounds'] as $counter) {
            $state[$counter] = max(0, (int) $state[$counter]);
        }
        if (is_array($state['pending'])
            && !is_int($state['pending']['based_on_number'] ?? null)
            && is_array($state['last_result'] ?? null)
            && is_int($state['last_result']['number'] ?? null)) {
            $state['pending']['based_on_number'] = $state['last_result']['number'];
        }
        return $state;
    }
}
