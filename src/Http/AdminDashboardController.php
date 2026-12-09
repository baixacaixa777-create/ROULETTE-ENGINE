<?php

declare(strict_types=1);

namespace RouletteEngine\Http;

use RouletteEngine\Persistence\SupabaseRoundRepository;
use RouletteEngine\Persistence\SupabaseSimulationRepository;
use RouletteEngine\Persistence\SupabaseCycleStateRepository;
use RouletteEngine\Persistence\SupabaseDailyReportRepository;
use RouletteEngine\Roulette\Statistics\ColumnEngine;
use RouletteEngine\Roulette\Statistics\PerformanceTracker;
use RouletteEngine\Roulette\Source\RoundsSource;
use RouletteEngine\Support\DailyReportCalendar;
use DateTimeImmutable;
use DateTimeZone;

final class AdminDashboardController
{
    public function __construct(
        private readonly string $adminToken,
        private readonly ?SupabaseRoundRepository $repository,
        private readonly ?SupabaseSimulationRepository $simulationRepository,
        private readonly ?RoundsSource $source,
        private readonly string $tableId,
        private readonly ?SupabaseCycleStateRepository $cycleRepository = null,
        private readonly ?SupabaseDailyReportRepository $dailyReportRepository = null,
    ) {
    }

    public function show(?string $authorization): void
    {
        if (!$this->isAuthorized($authorization)) {
            Response::json(401, ['status' => 'unauthorized']);
            return;
        }

        $dailyClose = ['implemented' => true, 'timezone' => 'America/Sao_Paulo',
            'next_scheduled_at' => (new DailyReportCalendar())->nextClose(new DateTimeImmutable('now', new DateTimeZone('America/Sao_Paulo')))->format(DATE_ATOM),
            'last_close' => null, 'delivery_status' => null, 'counts' => null, 'resolved' => null, 'hit_rate' => null];
        if ($this->dailyReportRepository !== null) {
            try {
                $latestDaily = $this->dailyReportRepository->latest();
                if ($latestDaily !== null) {
                    $dailyClose['last_close'] = $latestDaily['report_date'];
                    $dailyClose['delivery_status'] = $latestDaily['delivery_state'];
                    $dailyClose['counts'] = $latestDaily['counts'];
                    $dailyClose['resolved'] = $latestDaily['resolved'];
                    $dailyClose['hit_rate'] = $latestDaily['hit_rate'];
                }
            } catch (\Throwable) {
                $dailyClose['available'] = false;
            }
        }
        $database = ['configured' => $this->repository !== null, 'reachable' => null, 'latest_settled_at' => null];
        if ($this->repository !== null) {
            try {
                $latest = $this->repository->latestSettledAt($this->tableId);
                $database['reachable'] = true;
                $database['latest_settled_at'] = $latest?->format(DATE_ATOM);
                $database['latest_age_seconds'] = $latest === null
                    ? null
                    : max(0, (new DateTimeImmutable('now', new DateTimeZone('UTC')))->getTimestamp() - $latest->getTimestamp());
            } catch (\Throwable) {
                $database['reachable'] = false;
            }
        }
        $performance = ['available' => $this->simulationRepository !== null, 'run_count' => 0, 'runs' => [], 'error' => false];
        if ($this->simulationRepository !== null) {
            try {
                $performance = array_merge(
                    $performance,
                    (new PerformanceTracker())->summarize($this->simulationRepository->latest())
                );
            } catch (\Throwable) {
                $performance['error'] = true;
            }
        }
        $staleAfter = filter_var(getenv('COLLECTOR_STALE_AFTER_SECONDS') ?: '180', FILTER_VALIDATE_INT);
        if ($staleAfter === false || $staleAfter < 30 || $staleAfter > 86_400) {
            $staleAfter = 180;
        }
        $sourceStatus = [
            'configured' => $this->source !== null,
            'reachable' => null,
            'round_count' => null,
            'latest_age_seconds' => null,
            'fresh' => false,
        ];
        $latestObservedId = null;
        if ($this->source !== null) {
            try {
                $observed = $this->source->fetch();
                $latestObservedId = $observed === [] ? null : $observed[array_key_last($observed)]->roundId;
                $latestObserved = $observed === [] ? null : $observed[array_key_last($observed)]->settledAt;
                $sourceStatus['reachable'] = true;
                $sourceStatus['round_count'] = count($observed);
                $sourceStatus['latest_age_seconds'] = $latestObserved === null
                    ? null
                    : max(0, (new DateTimeImmutable('now', new DateTimeZone('UTC')))->getTimestamp() - $latestObserved->getTimestamp());
                $persistedFresh = is_int($database['latest_age_seconds'] ?? null)
                    && $database['latest_age_seconds'] <= $staleAfter;
                $sourceStatus['fresh'] = $latestObserved !== null
                    && $sourceStatus['latest_age_seconds'] <= $staleAfter
                    && $persistedFresh;
            } catch (\Throwable) {
                $sourceStatus['reachable'] = false;
            }
        }

        $analysis = [
            'available' => $this->repository !== null,
            'window' => null,
            'error' => false,
            'suspended' => true,
        ];
        $nextRoundProjection = null;
        if ($this->repository !== null && $sourceStatus['fresh']) {
            try {
                $windowSize = filter_var(getenv('ANALYSIS_WINDOW') ?: '50', FILTER_VALIDATE_INT);
                if ($windowSize === false || $windowSize < 1 || $windowSize > 5000) {
                    throw new \InvalidArgumentException('ANALYSIS_WINDOW is invalid.');
                }
                $history = $this->repository->latestRounds($this->tableId, 5000);
                if ($history !== [] && $history[array_key_last($history)]->roundId === $latestObservedId
                    && $this->checkpointMatches($latestObservedId)) {
                    $analysis['suspended'] = false;
                    $analysis['window'] = (new ColumnEngine())->analyze($history, $windowSize);
                    $latest = $history[array_key_last($history)];
                    $nextRoundProjection = [
                        'mode' => 'research_projection',
                        'classification' => 'experimental',
                        'advantage_certified' => false,
                        'operational_decision' => false,
                        'based_on_round_id' => $latest->roundId,
                        'based_on_settled_at' => $latest->settledAt->format(DATE_ATOM),
                        'strategies' => (new \RouletteEngine\Roulette\Statistics\StrategyLab(
                            analysisWindowSize: $windowSize
                        ))->nextSelections($history),
                    ];
                }
            } catch (\Throwable) {
                $analysis['error'] = true;
            }
        }

        $strategyEvaluations = [];
        $adaptiveSnapshot = null;
        foreach ($performance['runs'] ?? [] as $run) {
            $metrics = $run['metrics'] ?? [];
            if ($adaptiveSnapshot === null
                && ($run['table_id'] ?? null) === $this->tableId
                && ($metrics['evaluation_type'] ?? null) === 'corvo_operational_cycle'
                && is_array($metrics['state']['last_analysis'] ?? null)) {
                $state = $metrics['state'];
                $latestAnalysis = $state['last_analysis'];
                $adaptiveSnapshot = [
                    'classification' => 'experimental',
                    'snapshot_created_at' => $run['created_at'] ?? null,
                    'based_on_round_id' => $latestAnalysis['based_on_round_id'] ?? null,
                    'analysis_window' => $latestAnalysis['analysis_window'] ?? null,
                    'history_rounds' => $latestAnalysis['history_rounds'] ?? null,
                    'modo_duplo' => [
                        'selection' => $latestAnalysis['modes']['modo_duplo'] ?? null,
                        'ranking' => $latestAnalysis['rankings']['modo_duplo'] ?? [],
                        'operational_totals' => $state['mode_totals']['modo_duplo'] ?? null,
                    ],
                    'historical_risk' => [
                        'research_only' => true,
                        'ranking' => $latestAnalysis['rankings']['modo_risco'] ?? [],
                        'operational_totals' => $state['mode_totals']['modo_risco'] ?? null,
                    ],
                ];
            }
            if (($metrics['evaluation_type'] ?? null) !== 'strategy_lab_walk_forward') {
                continue;
            }
            $strategyId = (string) ($metrics['strategy_id'] ?? 'unknown');
            $modeId = (string) ($metrics['mode_id'] ?? 'unknown');
            $strategyEvaluations[$strategyId] ??= [
                'hypothesis' => $metrics['hypothesis'] ?? $strategyId,
                'modes' => [],
            ];
            if (isset($strategyEvaluations[$strategyId]['modes'][$modeId])) {
                continue;
            }
            $strategyEvaluations[$strategyId]['modes'][$modeId] = [
                'label' => $metrics['mode_label'] ?? $modeId,
                'selection_size' => $metrics['selection_size'] ?? null,
                'out_of_sample_rounds' => $metrics['out_of_sample_rounds'] ?? null,
                'direct' => $metrics['direct'] ?? null,
                'g1_virtual_only' => $metrics['g1'] ?? null,
                'theoretical_comparison' => $metrics['theoretical_comparison'] ?? null,
                'random_baseline' => $metrics['random_baseline'] ?? null,
            ];
        }

        Response::json(200, [
            'status' => 'ok',
            'application' => getenv('APP_NAME') ?: 'roulette-engine',
            'collector_enabled' => in_array(strtolower(getenv('COLLECTOR_ENABLED') ?: 'false'), ['true', '1', 'yes'], true),
            'source' => $sourceStatus,
            'continuity' => [
                'verified' => false,
                'limitation' => 'A fonte não documenta sequência completa; a adjacência no snapshot não comprova continuidade para liquidar ciclos.',
            ],
            'daily_close' => $dailyClose,
            'database' => $database,
            'analysis' => $analysis,
            'simulations' => ['mode' => 'virtual_only', 'performance' => $performance],
            'research' => [
                'mode' => 'virtual_only',
                'projection_enabled' => true,
                'source_fresh' => $sourceStatus['fresh'],
                'live_analysis_suspended' => $analysis['suspended'],
                'next_round_projection' => $nextRoundProjection,
                'adaptive_engine' => $adaptiveSnapshot,
                'strategy_lab' => $strategyEvaluations,
            ],
            'telegram' => [
                'configured' => trim(getenv('TELEGRAM_BOT_TOKEN') ?: '') !== ''
                    && trim(getenv('TELEGRAM_CHAT_ID') ?: '') !== '',
            ],
        ]);
    }

    /** Runs protected research and returns algorithmic projections from settled observations. */
    public function evaluateResearch(?string $authorization): void
    {
        if (!$this->isAuthorized($authorization)) {
            Response::json(401, ['status' => 'unauthorized']);
            return;
        }
        if ($this->repository === null || $this->simulationRepository === null || $this->source === null || $this->cycleRepository === null) {
            Response::json(503, ['status' => 'unavailable', 'reason' => 'research_dependencies_unavailable']);
            return;
        }

        try {
            $observed = $this->source->fetch();
            $latest = $observed === [] ? null : $observed[array_key_last($observed)];
            $age = $latest === null
                ? null
                : max(0, (new DateTimeImmutable('now', new DateTimeZone('UTC')))->getTimestamp() - $latest->settledAt->getTimestamp());
            $staleAfter = filter_var(getenv('COLLECTOR_STALE_AFTER_SECONDS') ?: '180', FILTER_VALIDATE_INT);
            if ($staleAfter === false || $staleAfter < 30 || $staleAfter > 86_400) {
                $staleAfter = 180;
            }
            if ($latest === null || $age === null || $age > $staleAfter) {
                Response::json(503, [
                    'status' => 'suspended',
                    'reason' => 'source_data_stale',
                    'latest_age_seconds' => $age,
                ]);
                return;
            }
            $persistedLatest = $this->repository->latestSettledAt($this->tableId);
            $persistedAge = $persistedLatest === null
                ? null
                : max(0, (new DateTimeImmutable('now', new DateTimeZone('UTC')))->getTimestamp() - $persistedLatest->getTimestamp());
            if ($persistedAge === null || $persistedAge > $staleAfter) {
                Response::json(503, [
                    'status' => 'suspended',
                    'reason' => 'persisted_round_history_stale',
                    'latest_age_seconds' => $persistedAge,
                ]);
                return;
            }

            $history = $this->repository->latestRounds($this->tableId, 1);
            $stored = $history === [] ? null : $history[array_key_last($history)];
            if ($stored === null || $stored->roundId !== $latest->roundId || !$this->checkpointMatches($stored->roundId)) {
                Response::json(503, ['status' => 'suspended', 'reason' => 'recovery_not_synchronized']);
                return;
            }

            $evaluations = (new \RouletteEngine\Roulette\Statistics\ColumnResearchService(
                $this->repository,
                $this->simulationRepository
            ))->evaluateStrategies($this->tableId, 30, 5000, 500, 20261206);
            $strategies = [];
            foreach ($evaluations as $evaluation) {
                $strategies[$evaluation['strategy_id']] = $evaluation['latest_projection'];
            }

            Response::json(200, [
                'status' => 'ok',
                'mode' => 'virtual_only',
                'latest_age_seconds' => $age,
                'hypothesis_mode_evaluations' => $evaluations,
                'next_round_projection' => [
                    'mode' => 'research_projection',
                    'classification' => 'experimental',
                    'advantage_certified' => false,
                    'operational_decision' => false,
                    'strategies' => $strategies,
                ],
            ]);
        } catch (\Throwable) {
            Response::json(502, ['status' => 'error', 'reason' => 'research_evaluation_failed']);
        }
    }

    private function checkpointMatches(string $roundId): bool
    {
        if ($this->cycleRepository === null) {
            return false;
        }
        try {
            $checkpoint = $this->cycleRepository->latest();
            return is_array($checkpoint) && ($checkpoint['last_processed_round_id'] ?? null) === $roundId;
        } catch (\Throwable) {
            return false;
        }
    }

    private function isAuthorized(?string $authorization): bool
    {
        return strlen($this->adminToken) >= 32
            && is_string($authorization)
            && hash_equals('Bearer ' . $this->adminToken, $authorization);
    }
}
