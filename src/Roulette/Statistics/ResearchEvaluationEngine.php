<?php

declare(strict_types=1);

namespace RouletteEngine\Roulette\Statistics;

use RouletteEngine\Roulette\Domain\Round;

/**
 * Joins historical analysis, walk-forward evaluation, and current hypothesis projections.
 */
final class ResearchEvaluationEngine
{
    public function __construct(
        private readonly ColumnEngine $columns = new ColumnEngine(),
        private readonly StrategyLab $strategies = new StrategyLab(),
    ) {
    }

    /** @param list<Round> $chronologicalRounds @return array<string,mixed> */
    public function evaluate(
        array $chronologicalRounds,
        int $minimumTrainingRounds = 30,
        int $randomBaselineRuns = 500,
        int $seed = 20261206,
    ): array {
        if ($chronologicalRounds === []) {
            throw new \InvalidArgumentException('Research evaluation requires observed rounds.');
        }
        $strategyLab = $this->strategies->evaluate(
            $chronologicalRounds,
            $minimumTrainingRounds,
            $randomBaselineRuns,
            $seed
        );
        $selections = $this->strategies->nextSelections($chronologicalRounds);
        $latest = $chronologicalRounds[array_key_last($chronologicalRounds)];
        $oosByStrategy = [];
        foreach ($strategyLab as $evaluation) {
            $oosByStrategy[$evaluation['strategy_id']][$evaluation['mode_id']] = [
                'trials' => $evaluation['direct']['trials'],
                'hits' => $evaluation['direct']['hits'],
                'hit_rate' => $evaluation['direct']['hit_rate'],
                'hit_rate_ci95' => $evaluation['direct']['hit_rate_ci95'],
                'roi' => $evaluation['direct']['roi'],
                'roi_ci95_approx' => $evaluation['direct']['roi_ci95_approx'],
                'random_baseline' => $evaluation['random_baseline'],
                'theoretical_comparison' => $evaluation['theoretical_comparison'],
            ];
        }
        $projections = [];
        foreach ($selections as $strategyId => $selection) {
            $ranked = $selection['ranked_columns'];
            $projections[$strategyId] = [
                'hypothesis' => $selection['hypothesis'],
                'classification' => 'experimental',
                'advantage_certified' => false,
                'operational_decision' => false,
                'source_round_id' => $latest->roundId,
                'source_settled_at' => $latest->settledAt->format(DATE_ATOM),
                'ranked_columns' => $ranked,
                'modes' => [
                    'modo_risco' => $ranked === null ? null : array_slice($ranked, 0, 1),
                    'modo_duplo' => $ranked === null ? null : array_slice($ranked, 0, 2),
                ],
                'probability_estimates' => [
                    'modo_risco' => self::probabilityEstimate($oosByStrategy[$strategyId]['modo_risco'] ?? null),
                    'modo_duplo' => self::probabilityEstimate($oosByStrategy[$strategyId]['modo_duplo'] ?? null),
                ],
                'walk_forward_out_of_sample' => $oosByStrategy[$strategyId] ?? [],
            ];
        }
        return [
            'mode' => 'virtual_only',
            'historical_analysis' => $this->columns->analyze(
                $chronologicalRounds,
                (int) (filter_var(getenv('ANALYSIS_WINDOW') ?: '50', FILTER_VALIDATE_INT) ?: 50)
            ),
            'strategy_lab' => $strategyLab,
            'next_round_projection' => [
                'mode' => 'research_projection',
                'classification' => 'experimental',
                'advantage_certified' => false,
                'operational_decision' => false,
                'generated_at' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format(DATE_ATOM),
                'based_on_round_id' => $latest->roundId,
                'based_on_settled_at' => $latest->settledAt->format(DATE_ATOM),
                'strategies' => $projections,
                'interpretation' => 'Algorithmic column projection for research; each rule is a separate hypothesis and historical performance is not a guarantee.',
            ],
        ];
    }

    private static function probabilityEstimate(?array $evaluation): ?array
    {
        if ($evaluation === null || !is_numeric($evaluation['hit_rate'] ?? null)) {
            return null;
        }
        return [
            'oos_trials' => $evaluation['trials'],
            'empirical_oos_hit_rate' => $evaluation['hit_rate'],
            'empirical_oos_hit_rate_ci95' => $evaluation['hit_rate_ci95'],
            'uniform_theoretical_hit_rate' => $evaluation['theoretical_comparison']['direct_hit_rate'] ?? null,
            'random_baseline_mean_hit_rate' => $evaluation['random_baseline']['mean_hit_rate'] ?? null,
        ];
    }
}
