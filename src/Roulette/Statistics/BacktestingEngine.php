<?php

declare(strict_types=1);

namespace RouletteEngine\Roulette\Statistics;

use Closure;
use RouletteEngine\Roulette\Domain\Round;

final class BacktestingEngine
{
    /**
     * Hypothesis callback receives past rounds only and returns column 1-3 or null (no trial).
     * @param list<Round> $chronologicalRounds
     */
    public function run(array $chronologicalRounds, callable $hypothesis, int $minimumTrainingRounds = 30): array
    {
        if ($minimumTrainingRounds < 1) {
            throw new \InvalidArgumentException('Minimum training rounds must be positive.');
        }
        $predict = Closure::fromCallable($hypothesis);
        $records = [];
        $hits = 0;
        foreach ($chronologicalRounds as $index => $round) {
            if ($index < $minimumTrainingRounds) {
                continue;
            }
            $history = array_slice($chronologicalRounds, 0, $index);
            $column = $predict($history);
            if ($column !== null && (!is_int($column) || $column < 1 || $column > 3)) {
                throw new \InvalidArgumentException('Hypothesis must return column 1-3 or null.');
            }
            if ($column === null) {
                continue;
            }
            $hit = $round->columnNo === $column;
            $hits += $hit ? 1 : 0;
            $records[] = [
                'round_id' => $round->roundId,
                'settled_at' => $round->settledAt->format(DATE_ATOM),
                'predicted_column' => $column,
                'observed_column' => $round->columnNo,
                'hit' => $hit,
                'net_units' => $hit ? 2 : -1,
            ];
        }
        $validation = new ValidationEngine();
        return [
            'mode' => 'walk_forward_expanding_window',
            'initial_training_rounds' => min(count($chronologicalRounds), $minimumTrainingRounds),
            'validation_rounds' => max(0, count($chronologicalRounds) - $minimumTrainingRounds),
            'records' => $records,
            'hits' => $hits,
            'trials' => count($records),
            'evaluation_started_at' => $records[0]['settled_at'] ?? null,
            'evaluation_ended_at' => $records === [] ? null : $records[array_key_last($records)]['settled_at'],
            'metrics' => (new RiskEngine())->summarize(array_column($records, 'net_units')),
            'validation' => $validation->compareColumnHitRate($hits, count($records)),
            'warning' => 'Chronological historical test only; results are not recommendations or guarantees.',
        ];
    }
}
