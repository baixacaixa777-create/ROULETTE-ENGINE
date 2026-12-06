<?php

declare(strict_types=1);

namespace RouletteEngine\Roulette\Statistics;

use RouletteEngine\Persistence\SupabaseRoundRepository;
use RouletteEngine\Persistence\SupabaseSimulationRepository;

final class ColumnResearchService
{
    public function __construct(
        private readonly SupabaseRoundRepository $rounds,
        private readonly SupabaseSimulationRepository $simulations,
        private readonly ColumnEngine $columns = new ColumnEngine(),
        private readonly BacktestingEngine $backtests = new BacktestingEngine(),
        private readonly SimulationEngine $simulator = new SimulationEngine(),
    ) {
    }

    public function analyze(string $tableId, int $windowSize = 100): array
    {
        $history = $this->rounds->latestRounds($tableId, $windowSize);
        return $this->columns->analyze($history, $windowSize);
    }

    public function backtest(
        string $tableId,
        callable $hypothesis,
        int $minimumTrainingRounds = 30,
        int $historyLimit = 5000,
    ): array {
        $history = $this->rounds->latestRounds($tableId, $historyLimit);
        return $this->backtests->run($history, $hypothesis, $minimumTrainingRounds);
    }

    /** Runs and durably records an explicitly supplied, virtual-only decision callback. */
    public function simulate(
        string $tableId,
        callable $decision,
        int $minimumTrainingRounds = 30,
        int $historyLimit = 5000,
    ): array {
        $history = $this->rounds->latestRounds($tableId, $historyLimit);
        $run = $this->simulator->run($history, $decision, $minimumTrainingRounds);
        $run['table_id'] = $tableId;
        $this->simulations->append($run);
        return $run;
    }

    /**
     * Evaluates every registered hypothesis independently and persists one audit run
     * per strategy/mode pair. Source history is loaded from Supabase in chronological order.
     *
     * @return list<array<string,mixed>>
     */
    public function evaluateStrategies(
        string $tableId,
        int $minimumTrainingRounds = 30,
        int $historyLimit = 5000,
        int $randomBaselineRuns = 500,
        int $seed = 20261206,
    ): array {
        if ($historyLimit < 1 || $historyLimit > 5000) {
            throw new \InvalidArgumentException('Strategy history limit must be between 1 and 5000.');
        }

        $history = $this->rounds->latestRounds($tableId, $historyLimit);
        if ($history === []) {
            throw new \RuntimeException('Strategy evaluation requires persisted source history.');
        }
        $research = (new ResearchEvaluationEngine($this->columns, new StrategyLab()))->evaluate(
            $history,
            $minimumTrainingRounds,
            $randomBaselineRuns,
            $seed
        );
        $evaluations = $research['strategy_lab'];
        $createdAt = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format(DATE_ATOM);

        foreach ($evaluations as $index => $evaluation) {
            $currentProjection = $research['next_round_projection']['strategies'][$evaluation['strategy_id']] ?? null;
            $evaluation['latest_projection'] = $currentProjection;
            $evaluations[$index] = $evaluation;
            $this->simulations->append([
                'simulation_id' => bin2hex(random_bytes(16)),
                'table_id' => $tableId,
                'created_at' => $createdAt,
                'mode' => 'virtual_only',
                'records' => $evaluation['records'],
                'metrics' => [
                    'evaluation_type' => 'strategy_lab_walk_forward',
                    'strategy_id' => $evaluation['strategy_id'],
                    'hypothesis' => $evaluation['hypothesis'],
                    'mode_id' => $evaluation['mode_id'],
                    'mode_label' => $evaluation['mode_label'],
                    'selection_size' => $evaluation['selection_size'],
                    'training_rounds' => $evaluation['training_rounds'],
                    'out_of_sample_rounds' => $evaluation['out_of_sample_rounds'],
                    'direct' => $evaluation['direct'],
                    'g1' => $evaluation['g1'],
                    'random_baseline' => $evaluation['random_baseline'],
                    'theoretical_comparison' => $evaluation['theoretical_comparison'],
                    'warning' => $evaluation['warning'],
                    'historical_analysis' => $research['historical_analysis'],
                    'latest_observed_round_id' => $history[array_key_last($history)]->roundId,
                    'latest_projection' => $currentProjection,
                ],
            ]);
        }

        return $evaluations;
    }
}
