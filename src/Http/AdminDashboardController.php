<?php

declare(strict_types=1);

namespace RouletteEngine\Http;

use RouletteEngine\Persistence\SupabaseRoundRepository;
use RouletteEngine\Persistence\SupabaseSimulationRepository;
use RouletteEngine\Roulette\Statistics\ColumnEngine;
use RouletteEngine\Roulette\Statistics\PerformanceTracker;
use RouletteEngine\Roulette\Source\RoundsSource;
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
    ) {
    }

    public function show(?string $authorization): void
    {
        if (strlen($this->adminToken) < 32 || !is_string($authorization)
            || !hash_equals('Bearer ' . $this->adminToken, $authorization)) {
            Response::json(401, ['status' => 'unauthorized']);
            return;
        }

        $database = ['configured' => $this->repository !== null, 'reachable' => null, 'latest_settled_at' => null];
        if ($this->repository !== null) {
            try {
                $latest = $this->repository->latestSettledAt($this->tableId);
                $database['reachable'] = true;
                $database['latest_settled_at'] = $latest?->format(DATE_ATOM);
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
        $analysis = ['available' => $this->repository !== null, 'window' => null, 'error' => false];
        if ($this->repository !== null) {
            try {
                $windowSize = filter_var(getenv('ANALYSIS_WINDOW_SIZE') ?: '100', FILTER_VALIDATE_INT);
                if ($windowSize === false || $windowSize < 1 || $windowSize > 5000) {
                    throw new \InvalidArgumentException('ANALYSIS_WINDOW_SIZE is invalid.');
                }
                $analysis['window'] = (new ColumnEngine())->analyze(
                    $this->repository->latestRounds($this->tableId, $windowSize),
                    $windowSize
                );
            } catch (\Throwable) {
                $analysis['error'] = true;
            }
        }
        $sourceStatus = ['configured' => $this->source !== null, 'reachable' => null, 'round_count' => null, 'latest_age_seconds' => null];
        if ($this->source !== null) {
            try {
                $observed = $this->source->fetch();
                $latestObserved = $observed === [] ? null : $observed[array_key_last($observed)]->settledAt;
                $sourceStatus['reachable'] = true;
                $sourceStatus['round_count'] = count($observed);
                $sourceStatus['latest_age_seconds'] = $latestObserved === null
                    ? null
                    : max(0, (new DateTimeImmutable('now', new DateTimeZone('UTC')))->getTimestamp() - $latestObserved->getTimestamp());
            } catch (\Throwable) {
                $sourceStatus['reachable'] = false;
            }
        }

        Response::json(200, [
            'status' => 'ok',
            'application' => getenv('APP_NAME') ?: 'roulette-engine',
            'collector_enabled' => in_array(strtolower(getenv('COLLECTOR_ENABLED') ?: 'false'), ['true', '1', 'yes'], true),
            'source' => $sourceStatus,
            'database' => $database,
            'analysis' => $analysis,
            'simulations' => ['mode' => 'virtual_only', 'performance' => $performance],
            'telegram' => [
                'configured' => trim(getenv('TELEGRAM_BOT_TOKEN') ?: '') !== ''
                    && trim(getenv('TELEGRAM_CHAT_ID') ?: '') !== '',
            ],
        ]);
    }
}
