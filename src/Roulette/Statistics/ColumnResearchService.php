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
}
