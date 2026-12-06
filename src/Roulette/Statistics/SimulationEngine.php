<?php

declare(strict_types=1);

namespace RouletteEngine\Roulette\Statistics;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use RouletteEngine\Roulette\Domain\Round;

final class SimulationEngine
{
    /**
     * Runs virtual one-unit column trials. Every decision is logged, including no-trial and losses.
     * The callback sees prior rounds only; null means no virtual trial.
     * @param list<Round> $chronologicalRounds
     * @return array{simulation_id:string,records:list<array<string,mixed>>,metrics:array<string,mixed>,created_at:string,mode:string}
     */
    public function run(array $chronologicalRounds, callable $decision, int $minimumTrainingRounds = 30): array
    {
        if ($minimumTrainingRounds < 1) {
            throw new \InvalidArgumentException('Minimum training rounds must be positive.');
        }
        $decide = Closure::fromCallable($decision);
        $records = [];
        $net = [];
        foreach ($chronologicalRounds as $index => $round) {
            $column = $index < $minimumTrainingRounds
                ? null
                : $decide(array_slice($chronologicalRounds, 0, $index));
            if ($column !== null && (!is_int($column) || $column < 1 || $column > 3)) {
                throw new \InvalidArgumentException('Simulation decision must be column 1-3 or null.');
            }
            $outcome = $column === null ? null : ($round->columnNo === $column ? 2 : -1);
            if ($outcome !== null) {
                $net[] = $outcome;
            }
            $records[] = [
                'round_id' => $round->roundId,
                'decision_column' => $column,
                'observed_column' => $round->columnNo,
                'net_units' => $outcome,
                'settled_at' => $round->settledAt->format(DATE_ATOM),
            ];
        }
        return [
            'simulation_id' => bin2hex(random_bytes(16)),
            'records' => $records,
            'metrics' => (new RiskEngine())->summarize($net),
            'initial_training_rounds' => min(count($chronologicalRounds), $minimumTrainingRounds),
            'validation_rounds' => max(0, count($chronologicalRounds) - $minimumTrainingRounds),
            'created_at' => (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format(DATE_ATOM),
            'mode' => 'virtual_only',
        ];
    }
}
