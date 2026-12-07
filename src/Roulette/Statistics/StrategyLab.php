<?php

declare(strict_types=1);

namespace RouletteEngine\Roulette\Statistics;

use Closure;
use RouletteEngine\Roulette\Domain\Round;

/**
 * Walk-forward evaluation of explicitly described column hypotheses.
 * All returned runs are virtual, out-of-sample evaluations of supplied observations.
 */
final class StrategyLab
{
    private const MODES = [
        'modo_risco' => ['label' => 'MODO RISCO', 'columns' => 1],
        'modo_duplo' => ['label' => 'MODO DUPLO', 'columns' => 2],
    ];

    private readonly ValidationEngine $validation;
    private readonly int $analysisWindowSize;

    public function __construct(?ValidationEngine $validation = null, ?int $analysisWindowSize = null)
    {
        $configuredWindow = $analysisWindowSize
            ?? filter_var(getenv('ANALYSIS_WINDOW') ?: '50', FILTER_VALIDATE_INT);
        if ($configuredWindow === false || $configuredWindow < 1 || $configuredWindow > 5000) {
            throw new \InvalidArgumentException('ANALYSIS_WINDOW must be between 1 and 5000.');
        }
        $this->validation = $validation ?? new ValidationEngine();
        $this->analysisWindowSize = $configuredWindow;
    }

    /**
     * @param list<Round> $chronologicalRounds Actual observations, oldest first.
     * @return list<array<string,mixed>>
     */
    public function evaluate(
        array $chronologicalRounds,
        int $minimumTrainingRounds = 30,
        int $randomBaselineRuns = 500,
        int $seed = 20261206,
    ): array {
        if ($minimumTrainingRounds < 1 || $randomBaselineRuns < 1 || $randomBaselineRuns > 10_000) {
            throw new \InvalidArgumentException('Strategy evaluation limits are invalid.');
        }
        foreach ($chronologicalRounds as $round) {
            if (!$round instanceof Round) {
                throw new \InvalidArgumentException('Strategy lab requires chronological Round observations.');
            }
        }

        $evaluations = [];
        foreach ($this->hypotheses() as $strategyId => $hypothesis) {
            $decisions = [];
            for ($index = $minimumTrainingRounds; $index < count($chronologicalRounds); $index++) {
                $windowSize = $strategyId === 'frequencia_minima_gatilho' ? 50 : $this->analysisWindowSize;
                $history = array_slice(
                    $chronologicalRounds,
                    max(0, $index - $windowSize),
                    min($index, $windowSize)
                );
                $decisions[$index] = $hypothesis['select']($history);
            }

            foreach (self::MODES as $modeId => $mode) {
                $evaluations[] = $this->evaluateMode(
                    $chronologicalRounds,
                    $minimumTrainingRounds,
                    $randomBaselineRuns,
                    $seed,
                    $strategyId,
                    $hypothesis['description'],
                    $decisions,
                    $modeId,
                    $mode
                );
            }
        }

        return $evaluations;
    }

    /** @param list<Round> $chronologicalRounds @return array<string,array{hypothesis:string,ranked_columns:?array}> */
    public function nextSelections(array $chronologicalRounds): array
    {
        foreach ($chronologicalRounds as $round) {
            if (!$round instanceof Round) {
                throw new \InvalidArgumentException('Strategy lab requires chronological Round observations.');
            }
        }
        $selections = [];
        foreach ($this->hypotheses() as $strategyId => $hypothesis) {
            $windowSize = $strategyId === 'frequencia_minima_gatilho' ? 50 : $this->analysisWindowSize;
            $window = array_slice($chronologicalRounds, -$windowSize);
            $selections[$strategyId] = [
                'hypothesis' => $hypothesis['description'],
                'ranked_columns' => $hypothesis['select']($window),
            ];
        }
        return $selections;
    }

    /**
     * Rank every hypothesis separately for each mode using only past observations.
     * The score is an exploratory ordering, not a probability or evidence of an edge.
     *
     * @param list<Round> $chronologicalRounds
     * @return array<string,mixed>
     */
    public function adaptiveSelection(array $chronologicalRounds): array
    {
        $rounds = array_slice($chronologicalRounds, -5000);
        $selections = $this->nextSelections($rounds);
        $count = count($rounds);
        $training = 30;
        $gateCount = min(1500, $count);
        $gateStart = $count - $gateCount;
        $gateFirstTrial = $gateStart + max(30, intdiv($gateCount, 2));
        $z = self::normalQuantile(1 - 0.05 / (2 * count($this->hypotheses()) * count(self::MODES)));
        $rankings = ['modo_risco' => [], 'modo_duplo' => []];
        $recentIds = [];
        foreach (array_slice($rounds, -$this->analysisWindowSize) as $round) {
            $recentIds[$round->roundId] = true;
        }

        foreach ($this->hypotheses() as $strategyId => $hypothesis) {
            $decisions = [];
            $windowSize = $strategyId === 'frequencia_minima_gatilho' ? 50 : $this->analysisWindowSize;
            for ($index = $training; $index < $count; $index++) {
                $decisions[$index] = $hypothesis['select'](array_slice(
                    $rounds,
                    max(0, $index - $windowSize),
                    min($index, $windowSize)
                ));
            }
            foreach (self::MODES as $modeId => $mode) {
                // Process one candidate at a time rather than retaining 22 full audit trails in memory.
                $evaluation = $this->evaluateMode(
                    $rounds, $training, 1, 20261206, $strategyId,
                    $hypothesis['description'], $decisions, $modeId, $mode
                );
                $recentRecords = array_slice($evaluation['records'], -$this->analysisWindowSize);
                $recentDirect = $this->metricsFromRecords($recentRecords, $mode['columns']);
                $recentCycles = array_values(array_filter(
                    $evaluation['g1']['records'],
                    static fn (array $cycle): bool => isset($recentIds[$cycle['cycle_round_id']])
                ));
                $recentG1 = $this->recentCycleMetrics($recentCycles);
                $gateRecords = array_slice($evaluation['records'], max(0, $gateFirstTrial - $training));
                $gateMetrics = $this->metricsFromRecords($gateRecords, $mode['columns']);
                $gateInterval = $this->validation->proportionInterval(
                    $gateMetrics['hits'], $gateMetrics['trials'], $z
                );
                $breakEven = $mode['columns'] / 3;
                $gatePassed = $gateCount >= 400
                    && $gateMetrics['trials'] >= 200
                    && $gateInterval !== null
                    && $gateInterval['lower'] > $breakEven;
                $historicalG1 = $evaluation['g1'];
                unset($historicalG1['records']);
                $historicalDirect = $evaluation['direct'];
                $ranked = $selections[$strategyId]['ranked_columns'];
                $rankings[$modeId][] = [
                    'strategy_id' => $strategyId,
                    'hypothesis' => $hypothesis['description'],
                    'mode_id' => $modeId,
                    'columns' => $ranked === null ? null : array_slice($ranked, 0, $mode['columns']),
                    'score' => self::adaptiveScore($historicalDirect, $recentDirect, $historicalG1, $recentG1, $breakEven),
                    'historical' => ['direct' => $historicalDirect, 'g1' => $historicalG1],
                    'recent' => ['rounds' => count($recentRecords), 'direct' => $recentDirect, 'g1' => $recentG1],
                    'statistical_gate' => [
                        'passed' => $gatePassed,
                        'trials' => $gateMetrics['trials'],
                        'hits' => $gateMetrics['hits'],
                        'adjusted_hit_rate_interval' => $gateInterval,
                        'break_even_hit_rate' => $breakEven,
                        'minimum_trials' => 200,
                        'advantage_certified' => false,
                        'note' => 'Critério OOS exploratório, ajustado por hipótese/modo; reavaliações e dependência temporal não estão corrigidas.',
                    ],
                ];
                unset($evaluation);
            }
        }

        $modes = [];
        foreach ($rankings as $modeId => &$candidates) {
            usort($candidates, static fn (array $a, array $b): int =>
                ($b['score'] <=> $a['score']) ?: strcmp($a['strategy_id'], $b['strategy_id'])
            );
            $modes[$modeId] = null;
            foreach ($candidates as $candidate) {
                if (is_array($candidate['columns']) && count($candidate['columns']) === self::MODES[$modeId]['columns']) {
                    $modes[$modeId] = $candidate;
                    break;
                }
            }
        }
        unset($candidates);

        $distribution = [1 => 0, 2 => 0, 3 => 0, 'zero' => 0];
        foreach (array_slice($rounds, -$this->analysisWindowSize) as $round) {
            $distribution[$round->columnNo ?? 'zero']++;
        }
        return [
            'mode' => 'experimental_virtual',
            'analysis_window' => $this->analysisWindowSize,
            'history_rounds' => $count,
            'window_distribution' => $distribution,
            'modes' => $modes,
            'rankings' => $rankings,
            'interpretation' => 'Ranking exploratório, não probabilidade nem certificação de vantagem.',
        ];
    }

    /** @param list<array<string,mixed>> $records */
    private function metricsFromRecords(array $records, int $selectionSize): array
    {
        $nets = [];
        foreach ($records as $record) {
            if ($record['trial']) {
                $nets[] = $record['net_units'];
            }
        }
        $hits = count(array_filter($nets, static fn (int $net): bool => $net > 0));
        return $this->financialMetrics($nets, count($nets) * $selectionSize, $hits, count($nets));
    }

    /** @param list<array<string,mixed>> $cycles */
    private function recentCycleMetrics(array $cycles): array
    {
        $nets = [];
        $stake = 0;
        $directHits = 0;
        $g1Hits = 0;
        $fullLosses = 0;
        foreach ($cycles as $cycle) {
            $nets[] = $cycle['direct_net_units'];
            if ($cycle['g1_net_units'] !== null) {
                $nets[] = $cycle['g1_net_units'];
            }
            $stake += $cycle['total_stake_units'];
            $directHits += $cycle['outcome'] === 'direct_hit' ? 1 : 0;
            $g1Hits += $cycle['outcome'] === 'g1_recovered' ? 1 : 0;
            $fullLosses += $cycle['outcome'] === 'full_loss' ? 1 : 0;
        }
        return [
            'cycles' => count($cycles),
            'direct_hits' => $directHits,
            'g1_hits' => $g1Hits,
            'full_losses' => $fullLosses,
            'unresolved' => count($cycles) - $directHits - $g1Hits - $fullLosses,
            'net_units' => array_sum($nets),
            'total_stake_units' => $stake,
            'roi' => $stake === 0 ? null : array_sum($nets) / $stake,
            'roi_ci95_approx' => self::meanRoiInterval($nets, $stake),
            'max_drawdown_units' => (new RiskEngine())->summarize($nets)['max_drawdown_units'],
        ];
    }

    private static function adaptiveScore(array $historical, array $recent, array $historicalG1, array $recentG1, float $breakEven): float
    {
        // Shrink small samples toward neutral; no value is a predicted success rate.
        $weight = static fn (int $n): float => $n / ($n + 20);
        $h = $weight($historical['trials']);
        $r = $weight($recent['trials']);
        $hg = $weight($historicalG1['cycles']);
        $rg = $weight($recentG1['cycles']);
        $drawdown = $historical['total_stake_units'] === 0 ? 0.0
            : min(1.0, $historical['max_drawdown_units'] / $historical['total_stake_units']);
        $recentDrawdown = $recent['total_stake_units'] === 0 ? 0.0
            : min(1.0, $recent['max_drawdown_units'] / $recent['total_stake_units']);
        return 0.25 * ($historical['roi'] ?? 0.0) * $h
            + 0.25 * ($recent['roi'] ?? 0.0) * $r
            + 0.15 * ($historicalG1['roi'] ?? 0.0) * $hg
            + 0.15 * ($recentG1['roi'] ?? 0.0) * $rg
            + 0.10 * (($historical['hit_rate_ci95']['lower'] ?? $breakEven) - $breakEven) * $h
            + 0.05 * (($recent['hit_rate_ci95']['lower'] ?? $breakEven) - $breakEven) * $r
            - 0.025 * $drawdown
            - 0.025 * $recentDrawdown;
    }

    /**
     * Selects a strategy only when both operational modes clear a multiplicity-adjusted
     * walk-forward lower confidence bound above their break-even hit rate.
     * Legacy compatibility only; the adaptive engine evaluates gates per mode and
     * does not use this combined selector as a prerequisite for experimentation.
     *
     * @param list<Round> $chronologicalRounds
     * @return array{strategy_id:string,ranked_columns:list<int>,oos_rounds:int,signal_rate:float,signal_trials:int,adjusted_lower_bounds:array{modo_risco:float,modo_duplo:float}}|null
     */
    public function validatedNextSelection(array $chronologicalRounds, int $minimumOosTrials = 200): ?array
    {
        foreach ($chronologicalRounds as $round) {
            if (!$round instanceof Round) {
                throw new \InvalidArgumentException('Strategy lab requires chronological Round observations.');
            }
        }
        if ($minimumOosTrials < 1) {
            throw new \InvalidArgumentException('Minimum OOS trial count must be positive.');
        }

        $window = array_slice($chronologicalRounds, -1500);
        if (count($window) < $minimumOosTrials * 2) {
            return null;
        }

        $trainingRounds = max(30, intdiv(count($window), 2));
        $evaluations = $this->evaluate($window, $trainingRounds, 1);
        $familySize = max(1, count($this->hypotheses()) * count(self::MODES));
        // Bonferroni-adjusted two-sided 95% family-wise coverage across candidates/modes.
        $z = self::normalQuantile(1 - (0.05 / (2 * $familySize)));
        $eligible = [];
        foreach ($evaluations as $evaluation) {
            $modeId = $evaluation['mode_id'];
            $trials = (int) $evaluation['direct']['trials'];
            if ($trials < $minimumOosTrials) {
                continue;
            }
            $hits = (int) $evaluation['direct']['hits'];
            $interval = $this->validation->proportionInterval($hits, $trials, $z);
            $breakEven = $modeId === 'modo_duplo' ? 2 / 3 : 1 / 3;
            if ($interval === null || $interval['lower'] <= $breakEven) {
                continue;
            }
            $eligible[$evaluation['strategy_id']][$modeId] = [
                'lower' => $interval['lower'],
                'trials' => $trials,
            ];
        }

        $selections = $this->nextSelections($window);
        $recentWindow = array_slice($window, -$this->analysisWindowSize);
        $best = null;
        foreach ($eligible as $strategyId => $modes) {
            if (!isset($modes['modo_risco'], $modes['modo_duplo'])) {
                continue;
            }
            $ranked = $selections[$strategyId]['ranked_columns'] ?? null;
            if (!is_array($ranked) || count($ranked) < 2) {
                continue;
            }
            $score = min($modes['modo_risco']['lower'] - (1 / 3), $modes['modo_duplo']['lower'] - (2 / 3));
            $signalCount = 0;
            $signalTrials = 0;
            $hypothesis = $this->hypotheses()[$strategyId]['select'];
            $windowSize = $strategyId === 'frequencia_minima_gatilho' ? 50 : $this->analysisWindowSize;
            $recentStart = count($window) - count($recentWindow);
            for ($index = $recentStart; $index < count($window); $index++) {
                $prior = array_slice(
                    $window,
                    max(0, $index - $windowSize),
                    min($index, $windowSize)
                );
                $signalTrials++;
                $signalCount += $hypothesis($prior) === null ? 0 : 1;
            }
            $signalRate = $signalTrials === 0 ? 0.0 : (float) $signalCount / $signalTrials;
            if ($best === null
                || $signalRate > $best['signal_rate']
                || ($signalRate === $best['signal_rate'] && $score > $best['score'])) {
                $best = [
                    'score' => $score,
                    'strategy_id' => $strategyId,
                    'ranked_columns' => $ranked,
                    'oos_rounds' => min($modes['modo_risco']['trials'], $modes['modo_duplo']['trials']),
                    'signal_rate' => $signalRate,
                    'signal_trials' => $signalTrials,
                    'adjusted_lower_bounds' => [
                        'modo_risco' => $modes['modo_risco']['lower'],
                        'modo_duplo' => $modes['modo_duplo']['lower'],
                    ],
                ];
            }
        }

        if ($best === null) {
            return null;
        }
        unset($best['score']);
        return $best;
    }

    /** @return array<string,array{description:string,select:Closure}> */
    private function hypotheses(): array
    {
        return [
            'permanencia_coluna' => [
                'description' => 'Repete a última coluna não-zero observada.',
                'select' => static function (array $history): ?array {
                    $last = self::lastColumns($history, 1);
                    return $last === [] ? null : self::rank($last[0]);
                },
            ],
            'alternancia_colunas' => [
                'description' => 'Se as duas últimas colunas não-zero diferirem, testa a repetição da anterior.',
                'select' => static function (array $history): ?array {
                    $last = self::lastColumns($history, 2);
                    return count($last) < 2 || $last[0] === $last[1] ? null : self::rank($last[1]);
                },
            ],
            'alternancia_com_interruptor' => [
                'description' => 'Reconhece A-B-A-X, em que X interrompe a alternância; testa B na sequência.',
                'select' => static function (array $history): ?array {
                    $last = array_slice($history, -4);
                    if (count($last) !== 4 || in_array(null, array_map(
                        static fn (Round $round): ?int => $round->columnNo,
                        $last
                    ), true)) {
                        return null;
                    }
                    [$a, $b, $repeat, $interruptor] = array_map(
                        static fn (Round $round): int => $round->columnNo,
                        $last
                    );
                    return $a === $repeat && $a !== $b && $interruptor !== $b
                        ? self::rank($b)
                        : null;
                },
            ],
            'permanencia_dupla' => [
                'description' => 'Só gera decisão quando as duas últimas colunas não-zero são iguais.',
                'select' => static function (array $history): ?array {
                    $last = self::lastColumns($history, 2);
                    return count($last) < 2 || $last[0] !== $last[1] ? null : self::rank($last[0]);
                },
            ],
            'permanencia_tripla' => [
                'description' => 'Só gera decisão quando as três últimas colunas não-zero são iguais.',
                'select' => static function (array $history): ?array {
                    $last = self::lastColumns($history, 3);
                    return count($last) < 3 || count(array_unique($last)) !== 1 ? null : self::rank($last[0]);
                },
            ],
            'frequencia_janela' => [
            'description' => 'Ordena as colunas pela frequência observada na janela recente; empate favorece a mais recente.',
            'select' => static function (array $history): ?array {
                if ($history === []) {
                    return null;
                }
                $counts = [1 => 0, 2 => 0, 3 => 0];
                $lastSeen = [1 => -1, 2 => -1, 3 => -1];
                foreach ($history as $offset => $round) {
                        if ($round->columnNo !== null) {
                            $counts[$round->columnNo]++;
                            $lastSeen[$round->columnNo] = $offset;
                        }
                    }
                    if (array_sum($counts) === 0) {
                        return null;
                    }
                    $columns = [1, 2, 3];
                    usort($columns, static fn (int $a, int $b): int =>
                        ($counts[$b] <=> $counts[$a])
                        ?: ($lastSeen[$b] <=> $lastSeen[$a])
                        ?: ($a <=> $b)
                    );
                    return $columns;
                },
            ],
            'frequencia_minima_gatilho' => [
                'description' => 'Nas últimas 50 rodadas, se a última for a única coluna menos frequente, exclui essa coluna e cobre as outras duas; zero e empates não acionam.',
                'select' => static function (array $history): ?array {
                    $window = array_slice($history, -50);
                    if (count($window) < 50 || $window[array_key_last($window)]->columnNo === null) {
                        return null;
                    }
                    $counts = [1 => 0, 2 => 0, 3 => 0];
                    foreach ($window as $round) {
                        if ($round->columnNo !== null) {
                            $counts[$round->columnNo]++;
                        }
                    }
                    $minimum = min($counts);
                    $least = array_keys($counts, $minimum, true);
                    if (count($least) !== 1 || $window[array_key_last($window)]->columnNo !== $least[0]) {
                        return null;
                    }
                    $remaining = array_values(array_filter([1, 2, 3], static fn (int $column): bool => $column !== $least[0]));
                    usort($remaining, static fn (int $a, int $b): int => ($counts[$b] <=> $counts[$a]) ?: ($a <=> $b));
                    return $remaining;
                },
            ],
            'transicao_coluna' => [
                'description' => 'Estima a coluna seguinte pela transição mais frequente após a última coluna não-zero observada.',
                'select' => static function (array $history): ?array {
                    $last = self::lastColumns($history, 1);
                    if ($last === []) {
                        return null;
                    }
                    $counts = [1 => 0, 2 => 0, 3 => 0];
                    for ($index = 0; $index + 1 < count($history); $index++) {
                        if ($history[$index]->columnNo === $last[0] && $history[$index + 1]->columnNo !== null) {
                            $counts[$history[$index + 1]->columnNo]++;
                        }
                    }
                    if (array_sum($counts) === 0) {
                        return null;
                    }
                    $columns = [1, 2, 3];
                    usort($columns, static fn (int $a, int $b): int => ($counts[$b] <=> $counts[$a]) ?: ($a <=> $b));
                    return $columns;
                },
            ],
            'distribuicao_apos_zero' => [
                'description' => 'Hipótese operacionalizada do ebook: após zero, cobre as colunas 2 e 3; MODO RISCO isola a coluna 2.',
                'select' => static function (array $history): ?array {
                    if ($history === [] || $history[array_key_last($history)]->number !== 0) {
                        return null;
                    }
                    return [2, 3, 1];
                },
            ],
            'exclusao_de_coluna' => [
                'description' => 'Exclui a última coluna observada; o modo duplo cobre as outras duas. O modo risco escolhe a menos frequente das duas em até 12 observações anteriores.',
                'select' => static function (array $history): ?array {
                    $last = self::lastColumns($history, 1);
                    if ($last === []) {
                        return null;
                    }
                    $excluded = $last[0];
                    $remaining = array_values(array_filter([1, 2, 3], static fn (int $column): bool => $column !== $excluded));
                    $window = array_slice($history, -12);
                    $counts = [1 => 0, 2 => 0, 3 => 0];
                    foreach ($window as $round) {
                        if ($round->columnNo !== null) {
                            $counts[$round->columnNo]++;
                        }
                    }
                    usort($remaining, static fn (int $a, int $b): int => ($counts[$a] <=> $counts[$b]) ?: ($a <=> $b));
                    return $remaining;
                },
            ],
            'camuflados_numericos' => [
                'description' => 'Usa a lista de camuflados (alvos 0–9) do ebook; após três resultados consecutivos compartilharem um alvo, ordena colunas pela cobertura desse grupo.',
                'select' => static function (array $history): ?array {
                    $lastThree = array_slice($history, -3);
                    if (count($lastThree) !== 3) {
                        return null;
                    }
                    $targets = self::camouflageTargets($lastThree[0]->number);
                    $targets = array_values(array_filter(
                        $targets,
                        static fn (int $target): bool =>
                            in_array($target, self::camouflageTargets($lastThree[1]->number), true)
                            && in_array($target, self::camouflageTargets($lastThree[2]->number), true)
                    ));
                    if ($targets === []) {
                        return null;
                    }
                    $target = $targets[0];
                    $members = self::CAMOUFLAGE_GROUPS[$target];
                    $counts = [1 => 0, 2 => 0, 3 => 0];
                    foreach ($members as $number) {
                        $column = $number === 0 ? null : ((($number - 1) % 3) + 1);
                        if ($column !== null) {
                            $counts[$column]++;
                        }
                    }
                    $columns = [1, 2, 3];
                    usort($columns, static fn (int $a, int $b): int => ($counts[$b] <=> $counts[$a]) ?: ($a <=> $b));
                    return $columns;
                },
            ],
        ];
    }

    /** Camouflage target groups transcribed from the supplied ebook; overlaps are intentional. */
    private const CAMOUFLAGE_GROUPS = [
        0 => [19, 25, 28],
        1 => [12, 21, 23, 32, 34, 29],
        2 => [13, 11, 31, 21, 4],
        3 => [12, 21, 25, 36],
        4 => [13, 15, 22, 26, 31, 28, 8],
        5 => [14, 16, 23, 27, 32, 30],
        6 => [15, 17, 23, 24, 32, 33, 12],
        7 => [16, 18, 25, 34, 29],
        8 => [17, 19, 26, 24, 35, 16],
        9 => [18, 27, 36],
    ];

    /** @param array<int,?array> $decisions */
    private function evaluateMode(
        array $rounds,
        int $trainingRounds,
        int $baselineRuns,
        int $seed,
        string $strategyId,
        string $description,
        array $decisions,
        string $modeId,
        array $mode,
    ): array {
        $size = $mode['columns'];
        $records = [];
        $bets = [];
        for ($index = $trainingRounds; $index < count($rounds); $index++) {
            $ranked = $decisions[$index] ?? null;
            $selected = $ranked === null ? null : array_slice($ranked, 0, $size);
            $round = $rounds[$index];
            $record = [
                'round_id' => $round->roundId,
                'decision_based_on_round_id' => $rounds[$index - 1]->roundId,
                'decision_based_on_settled_at' => $rounds[$index - 1]->settledAt->format(DATE_ATOM),
                'decision_type' => 'retrospective_walk_forward',
                'settled_at' => $round->settledAt->format(DATE_ATOM),
                'observed_number' => $round->number,
                'observed_column' => $round->columnNo,
                'decision_columns' => $selected,
                'trial' => $selected !== null,
                'net_units' => $selected === null ? null : self::netForSelection($round->columnNo, $selected, 1),
            ];
            $records[] = $record;
            if ($selected !== null) {
                $bets[] = ['round' => $round, 'columns' => $selected, 'record_index' => array_key_last($records)];
            }
        }

        $direct = $this->summarizeDirect($bets, $size);
        $g1 = $this->summarizeG1($rounds, $trainingRounds, $decisions, $size);
        $random = $this->randomBaseline($bets, $size, $baselineRuns, $seed ^ crc32($strategyId . $modeId));
        $theoreticalHitRate = ($size * 12) / 37;

        return [
            'strategy_id' => $strategyId,
            'hypothesis' => $description,
            'mode_id' => $modeId,
            'mode_label' => $mode['label'],
            'selection_size' => $size,
            'mode' => 'virtual_only',
            'training_rounds' => min($trainingRounds, count($rounds)),
            'out_of_sample_rounds' => max(0, count($rounds) - $trainingRounds),
            'direct' => $direct,
            'g1' => $g1,
            'random_baseline' => $random,
            'theoretical_comparison' => [
                'wheel' => 'European single-zero (0–36)',
                'direct_hit_rate' => $theoreticalHitRate,
                'direct_expected_roi' => -1 / 37,
                'g1_expected_roi' => -1 / 37,
                'note' => 'Referência matemática para aposta uniforme; não é previsão. ROI considera todo o valor apostado, inclusive G1.',
            ],
            'records' => $records,
            'warning' => 'Walk-forward evaluation is historical; the independent next-round projection is algorithmic research, not a guaranteed result.',
        ];
    }

    /** @param list<array{round:Round,columns:list<int>,record_index:int}> $bets */
    private function summarizeDirect(array $bets, int $selectionSize): array
    {
        $nets = [];
        $hits = 0;
        $totalStake = count($bets) * $selectionSize;
        foreach ($bets as $bet) {
            $net = self::netForSelection($bet['round']->columnNo, $bet['columns'], 1);
            $nets[] = $net;
            $hits += $net > 0 ? 1 : 0;
        }

        return $this->financialMetrics($nets, $totalStake, $hits, count($bets));
    }

    /** @param array<int,?array> $decisions */
    private function summarizeG1(array $rounds, int $trainingRounds, array $decisions, int $selectionSize): array
    {
        $nets = [];
        $records = [];
        $stake = 0;
        $directHits = 0;
        $directLosses = 0;
        $retryCount = 0;
        $retryHits = 0;
        $fullLosses = 0;
        $recovered = 0;
        $unresolved = 0;
        $cycles = 0;
        $index = $trainingRounds;

        while ($index < count($rounds)) {
            $ranked = $decisions[$index] ?? null;
            if ($ranked === null) {
                $index++;
                continue;
            }
            $columns = array_slice($ranked, 0, $selectionSize);
            $net = self::netForSelection($rounds[$index]->columnNo, $columns, 1);
            $nets[] = $net;
            $stake += $selectionSize;
            $cycles++;
            $cycle = [
                'cycle_round_id' => $rounds[$index]->roundId,
                'selected_columns' => $columns,
                'direct_number' => $rounds[$index]->number,
                'direct_net_units' => $net,
                'g1_round_id' => null,
                'g1_number' => null,
                'g1_net_units' => null,
                'total_stake_units' => $selectionSize,
                'outcome' => $net > 0 ? 'direct_hit' : 'direct_loss',
            ];

            if ($net > 0) {
                $directHits++;
                $records[] = $cycle;
                $index++;
                continue;
            }

            $directLosses++;
            if ($index + 1 >= count($rounds)) {
                $unresolved++;
                $cycle['outcome'] = 'unresolved_at_sample_end';
                $records[] = $cycle;
                $index++;
                continue;
            }

            $retryNet = self::netForSelection($rounds[$index + 1]->columnNo, $columns, 2);
            $nets[] = $retryNet;
            $stake += $selectionSize * 2;
            $cycle['g1_round_id'] = $rounds[$index + 1]->roundId;
            $cycle['g1_number'] = $rounds[$index + 1]->number;
            $cycle['g1_net_units'] = $retryNet;
            $cycle['total_stake_units'] += $selectionSize * 2;
            $retryCount++;
            $retryHits += $retryNet > 0 ? 1 : 0;
            if ($retryNet > 0) {
                $recovered++;
                $cycle['outcome'] = 'g1_recovered';
            } else {
                $fullLosses++;
                $cycle['outcome'] = 'full_loss';
            }
            $records[] = $cycle;
            $index += 2;
        }

        $allNets = $nets;
        $risk = (new RiskEngine())->summarize($allNets);
        $eligibleLosses = $retryCount;
        $resolvedSuccesses = $directHits + $recovered;
        $resolvedCycles = $cycles - $unresolved;

        return [
            'definition' => 'Virtual only: one base stake per selected column; after a losing cycle, one retry on the next observed round with twice the stake per same column. No overlapping cycles; zero is a loss.',
            'cycles' => $cycles,
            'direct_hits' => $directHits,
            'direct_losses' => $directLosses,
            'g1_retries' => $retryCount,
            'g1_hits' => $retryHits,
            'full_losses' => $fullLosses,
            'unresolved_g1_losses_at_sample_end' => $unresolved,
            'recovered_loss_rate' => $eligibleLosses === 0 ? null : $recovered / $eligibleLosses,
            'recovered_loss_rate_ci95' => $this->validation->proportionInterval($recovered, $eligibleLosses),
            'cycle_success_rate' => $resolvedCycles === 0 ? null : $resolvedSuccesses / $resolvedCycles,
            'cycle_success_rate_ci95' => $this->validation->proportionInterval($resolvedSuccesses, $resolvedCycles),
            'net_units' => array_sum($allNets),
            'total_stake_units' => $stake,
            'roi' => $stake === 0 ? null : array_sum($allNets) / $stake,
            'roi_ci95_approx' => self::meanRoiInterval($allNets, $stake),
            'max_drawdown_units' => $risk['max_drawdown_units'],
            'losses' => $directLosses + $fullLosses,
            'records' => $records,
        ];
    }

    /** @param list<array{round:Round,columns:list<int>,record_index:int}> $bets */
    private function randomBaseline(array $bets, int $selectionSize, int $runs, int $seed): array
    {
        if ($bets === []) {
            return [
                'method' => 'Repetições de escolhas aleatórias uniformes, sobre as mesmas rodadas reais fora da amostra.',
                'runs' => $runs,
                'trials' => 0,
                'mean_hit_rate' => null,
                'mean_roi' => null,
                'roi_interval_95_percentile' => null,
                'probability_random_roi_at_least_observed' => null,
            ];
        }

        $state = $seed & 0x7fffffff;
        if ($state === 0) {
            $state = 246353424;
        }
        $rois = [];
        $hitRates = [];
        foreach (range(1, $runs) as $_) {
            $net = 0;
            $hits = 0;
            foreach ($bets as $bet) {
                $first = self::nextRandomColumn($state);
                $columns = [$first];
                if ($selectionSize === 2) {
                    $second = self::nextRandomColumn($state);
                    while ($second === $first) {
                        $second = self::nextRandomColumn($state);
                    }
                    $columns[] = $second;
                }
                $outcome = self::netForSelection($bet['round']->columnNo, $columns, 1);
                $net += $outcome;
                $hits += $outcome > 0 ? 1 : 0;
            }
            $rois[] = $net / (count($bets) * $selectionSize);
            $hitRates[] = $hits / count($bets);
        }

        $observedNet = array_sum(array_map(
            static fn (array $bet): int => self::netForSelection($bet['round']->columnNo, $bet['columns'], 1),
            $bets
        ));
        $observedRoi = $observedNet / (count($bets) * $selectionSize);
        $atLeast = count(array_filter($rois, static fn (float $roi): bool => $roi >= $observedRoi));
        sort($rois, SORT_NUMERIC);
        sort($hitRates, SORT_NUMERIC);

        return [
            'method' => 'Monte Carlo determinístico: escolhas uniformes de 1 ou 2 colunas, mesmas rodadas reais fora da amostra; não gera nem substitui resultados observados.',
            'runs' => $runs,
            'trials' => count($bets),
            'mean_hit_rate' => array_sum($hitRates) / count($hitRates),
            'mean_roi' => array_sum($rois) / count($rois),
            'roi_interval_95_percentile' => [
                'lower' => self::percentile($rois, 0.025),
                'upper' => self::percentile($rois, 0.975),
            ],
            'probability_random_roi_at_least_observed' => ($atLeast + 1) / ($runs + 1),
            'observed_roi' => $observedRoi,
        ];
    }

    /** @param list<int> $nets */
    private function financialMetrics(array $nets, int $totalStake, int $hits, int $trials): array
    {
        $risk = (new RiskEngine())->summarize($nets);
        return [
            'trials' => $trials,
            'hits' => $hits,
            'losses' => $trials - $hits,
            'hit_rate' => $trials === 0 ? null : $hits / $trials,
            'hit_rate_ci95' => $this->validation->proportionInterval($hits, $trials),
            'net_units' => array_sum($nets),
            'total_stake_units' => $totalStake,
            'roi' => $totalStake === 0 ? null : array_sum($nets) / $totalStake,
            'roi_ci95_approx' => self::meanRoiInterval($nets, $totalStake),
            'max_drawdown_units' => $risk['max_drawdown_units'],
        ];
    }

    /** @param list<int> $nets */
    private static function meanRoiInterval(array $nets, int $stake): ?array
    {
        $count = count($nets);
        if ($count < 2 || $stake === 0) {
            return null;
        }
        $mean = array_sum($nets) / $count;
        $variance = array_sum(array_map(static fn (int $net): float => ($net - $mean) ** 2, $nets)) / ($count - 1);
        $margin = 1.959963984540054 * sqrt($variance / $count) * $count / $stake;
        $roi = array_sum($nets) / $stake;
        return ['lower' => $roi - $margin, 'upper' => $roi + $margin, 'method' => 'normal approximation; exploratory'];
    }

    private static function netForSelection(?int $observedColumn, array $columns, int $stakePerColumn): int
    {
        $net = 0;
        foreach ($columns as $column) {
            $net += $observedColumn === $column ? 2 * $stakePerColumn : -$stakePerColumn;
        }
        return $net;
    }

    private static function nextRandomColumn(int &$state): int
    {
        // xorshift32; local state keeps tests deterministic without changing PHP's global RNG.
        $state ^= ($state << 13) & 0x7fffffff;
        $state ^= ($state >> 17);
        $state ^= ($state << 5) & 0x7fffffff;
        $state &= 0x7fffffff;
        return ($state % 3) + 1;
    }

    private static function normalQuantile(float $probability): float
    {
        // Acklam inverse-normal approximation; probability is strictly between 0 and 1.
        $a = [-39.6968302866538, 220.946098424521, -275.928510446969, 138.357751867269, -30.6647980661472, 2.50662827745924];
        $b = [-54.4760987982241, 161.585836858041, -155.698979859887, 66.8013118877197, -13.2806815528857];
        $c = [-0.00778489400243029, -0.322396458041136, -2.40075827716184, -2.54973253934373, 4.37466414146497, 2.93816398269878];
        $d = [0.00778469570904146, 0.32246712907004, 2.445134137143, 3.75440866190742];
        $low = 0.02425;
        $high = 1 - $low;

        if ($probability < $low) {
            $q = sqrt(-2 * log($probability));
            return (((((($c[0] * $q + $c[1]) * $q + $c[2]) * $q + $c[3]) * $q + $c[4]) * $q + $c[5])
                / (((($d[0] * $q + $d[1]) * $q + $d[2]) * $q + $d[3]) * $q + 1));
        }
        if ($probability > $high) {
            return -self::normalQuantile(1 - $probability);
        }
        $q = $probability - 0.5;
        $r = $q * $q;
        return (((((($a[0] * $r + $a[1]) * $r + $a[2]) * $r + $a[3]) * $r + $a[4]) * $r + $a[5]) * $q)
            / (((((($b[0] * $r + $b[1]) * $r + $b[2]) * $r + $b[3]) * $r + $b[4]) * $r + 1));
    }

    private static function percentile(array $sorted, float $fraction): float
    {
        if (count($sorted) === 1) {
            return $sorted[0];
        }
        $position = $fraction * (count($sorted) - 1);
        $lower = (int) floor($position);
        $upper = (int) ceil($position);
        if ($lower === $upper) {
            return $sorted[$lower];
        }
        $weight = $position - $lower;
        return $sorted[$lower] * (1 - $weight) + $sorted[$upper] * $weight;
    }

    /** @param list<Round> $history @return list<int> */
    private static function lastColumns(array $history, int $count): array
    {
        $columns = [];
        for ($index = count($history) - 1; $index >= 0 && count($columns) < $count; $index--) {
            if ($history[$index]->columnNo !== null) {
                $columns[] = $history[$index]->columnNo;
            }
        }
        return $columns;
    }

    /** @return list<int> */
    private static function rank(int $preferred): array
    {
        return [$preferred, ...array_values(array_filter([1, 2, 3], static fn (int $column): bool => $column !== $preferred))];
    }

    /** @return list<int> Numeric camouflage target groups containing the result. */
    private static function camouflageTargets(int $number): array
    {
        $targets = [];
        foreach (self::CAMOUFLAGE_GROUPS as $target => $members) {
            if (in_array($number, $members, true)) {
                $targets[] = $target;
            }
        }
        return $targets;
    }
}
