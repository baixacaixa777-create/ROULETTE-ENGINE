<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

use RouletteEngine\Collector\RoundCollector;
use RouletteEngine\Infrastructure\Http\HttpException;
use RouletteEngine\Infrastructure\Http\RetryingHttpClient;
use RouletteEngine\Infrastructure\Http\StreamHttpTransport;
use RouletteEngine\Persistence\SupabaseRoundRepository;
use RouletteEngine\Persistence\SupabaseDeliveryLedger;
use RouletteEngine\Persistence\SupabaseCycleStateRepository;
use RouletteEngine\Roulette\Domain\RoundParser;
use RouletteEngine\Roulette\Statistics\ColumnEngine;
use RouletteEngine\Roulette\Statistics\OperationalCycle;
use RouletteEngine\Roulette\Statistics\StrategyLab;
use RouletteEngine\Roulette\Source\EvolutionRoundsClient;
use RouletteEngine\Support\CollectorConfig;
use RouletteEngine\Support\Logger;
use RouletteEngine\Telegram\TelegramFormatter;
use RouletteEngine\Telegram\TelegramNotificationGate;
use RouletteEngine\Telegram\TelegramService;

$running = true;

if (function_exists('pcntl_async_signals') && function_exists('pcntl_signal')) {
    pcntl_async_signals(true);
    pcntl_signal(SIGTERM, static function () use (&$running): void {
        $running = false;
    });
    pcntl_signal(SIGINT, static function () use (&$running): void {
        $running = false;
    });
}

try {
    $config = CollectorConfig::fromEnvironment();
} catch (Throwable $exception) {
    Logger::log('error', 'Collector configuration is invalid', [
        'configuration_error' => $exception->getMessage(),
    ]);
    $config = null;
}

if ($config === null || !$config->enabled) {
    Logger::log('info', 'Collector is disabled; no source or database requests will be made');
    while ($running) {
        sleep(1);
    }
    Logger::log('info', 'Collector worker stopped');
    exit(0);
}

$httpClient = new RetryingHttpClient(
    new StreamHttpTransport($config->timeoutSeconds),
    maxAttempts: 3,
    baseDelayMilliseconds: 500
);

$source = new EvolutionRoundsClient(
    $httpClient,
    $config->apiUrl,
    new RoundParser($config->tableId)
);
$repository = new SupabaseRoundRepository(
    $httpClient,
    $config->supabaseUrl,
    $config->serviceRoleKey
);
$deliveryLedger = new SupabaseDeliveryLedger(
    $httpClient,
    $config->supabaseUrl,
    $config->serviceRoleKey,
    $config->tableId
);
$cycleStateRepository = new SupabaseCycleStateRepository(
    $httpClient,
    $config->supabaseUrl,
    $config->serviceRoleKey,
    $config->tableId
);
$operationalCycle = new OperationalCycle();
$collector = new RoundCollector(
    $source,
    $repository,
    $config->tableId,
    $config->staleAfterSeconds,
    $config->gapThresholdSeconds
);
$pollIntervalSeconds = min($config->intervalSeconds, 5);
$telegram = null;
$telegramFormatter = null;
$telegramGate = new TelegramNotificationGate();
$deploymentAnnouncementAttempted = false;
$telegramMinimumInterval = 300;
$telegramIntervalValid = true;
$configuredMinimumInterval = getenv('TELEGRAM_MIN_INTERVAL_SECONDS');
if ($configuredMinimumInterval !== false && trim($configuredMinimumInterval) !== '') {
    $parsedMinimumInterval = filter_var($configuredMinimumInterval, FILTER_VALIDATE_INT);
    if ($parsedMinimumInterval === false || $parsedMinimumInterval < 0 || $parsedMinimumInterval > 86_400) {
        $telegramIntervalValid = false;
    } else {
        $telegramMinimumInterval = $parsedMinimumInterval;
    }
}
$telegramEnabled = strtolower(trim(getenv('TELEGRAM_REPORTS_ENABLED') ?: 'false'));
if (!$telegramIntervalValid) {
    Logger::log('error', 'Telegram notification interval is invalid; reports remain disabled');
} elseif (!in_array($telegramEnabled, ['true', 'false', '1', '0', 'yes', 'no'], true)) {
    Logger::log('error', 'Telegram report setting is invalid; reports remain disabled');
} elseif (in_array($telegramEnabled, ['true', '1', 'yes'], true)) {
    $token = trim(getenv('TELEGRAM_BOT_TOKEN') ?: '');
    $chatId = trim(getenv('TELEGRAM_CHAT_ID') ?: '');
    if ($token !== '' && $chatId !== '') {
        $telegram = new TelegramService($httpClient, $token, $chatId);
        try {
            $telegramFormatter = new TelegramFormatter(
                trim(getenv('TELEGRAM_STATISTICS_URL') ?: ''),
                trim(getenv('TELEGRAM_METHODOLOGY_URL') ?: '')
            );
        } catch (Throwable $exception) {
            Logger::log('error', 'Telegram button URL configuration is invalid; reports remain disabled');
            $telegram = null;
        }
    } else {
        Logger::log('warning', 'Telegram reports requested but credentials are not configured');
    }
}

$telegramErrorContext = static function (Throwable $exception): array {
    $context = ['error_type' => get_class($exception)];
    if ($exception instanceof TypeError) {
        $context['error_file'] = basename($exception->getFile());
        $context['error_line'] = $exception->getLine();
        $context['error_message'] = substr($exception->getMessage(), 0, 240);
    }
    if ($exception instanceof HttpException) {
        if ($exception->statusCode !== null) {
            $context['http_status'] = $exception->statusCode;
        }
        if ($exception->responseBody !== null) {
            $decoded = json_decode($exception->responseBody, true);
            $description = is_array($decoded) && is_string($decoded['description'] ?? null)
                ? $decoded['description']
                : '';
            if ($description !== '') {
                $context['http_description'] = substr($description, 0, 240);
            }
        }
    }
    return $context;
};

$publishUnavailableNotice = static function (string $eventKey, string $sourceName, string $reference) use (
    &$telegram,
    &$telegramFormatter,
    $deliveryLedger,
    $telegramGate,
    $telegramMinimumInterval,
    $telegramErrorContext
): void {
    if ($telegram === null || $telegramFormatter === null) {
        return;
    }
    try {
        $claimKey = 'notice:' . $eventKey;
        if ($deliveryLedger->claim($claimKey, 'api_unavailable', ['source' => $sourceName])) {
            $telegram->publishHtml(
                $telegramFormatter->apiUnavailable($sourceName, $reference),
                $telegramFormatter->inlineKeyboard()
            );
        }
    } catch (Throwable $telegramException) {
        Logger::log('error', 'Telegram source-status notice failed', $telegramErrorContext($telegramException));
    }
};

$publishCycleMessage = static function (string $eventKey, string $eventType, string $html) use (
    $deliveryLedger,
    &$telegram,
    &$telegramFormatter,
    $telegramErrorContext
): void {
    if ($telegram === null || $telegramFormatter === null) {
        return;
    }
    try {
        if ($deliveryLedger->claim(
            'cycle:' . $eventKey,
            $eventType,
            ['table_id' => getenv('ROULETTE_TABLE_ID') ?: '']
        )) {
            $telegram->publishHtml($html, $telegramFormatter->inlineKeyboard());
        }
    } catch (Throwable $exception) {
        Logger::log('error', 'Operational cycle Telegram message failed', $telegramErrorContext($exception));
    }
};

Logger::log('info', 'Collector worker started', [
    'table_id' => $config->tableId,
    'interval_seconds' => $pollIntervalSeconds,
    'configured_interval_seconds' => $config->intervalSeconds,
]);

$deploymentId = trim(getenv('RENDER_GIT_COMMIT') ?: '');
if ($deploymentId === '' || preg_match('/\A[a-fA-F0-9]{7,64}\z/', $deploymentId) !== 1) {
    $files = [];
    foreach (['src', 'bin', 'public'] as $directory) {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator(dirname(__DIR__) . '/' . $directory, FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $file) {
            if ($file->isFile() && str_ends_with($file->getFilename(), '.php')) {
                $relative = str_replace('\\', '/', substr($file->getPathname(), strlen(dirname(__DIR__)) + 1));
                $files[$relative] = hash_file('sha256', $file->getPathname());
            }
        }
    }
    ksort($files);
    $deploymentId = substr(hash('sha256', json_encode($files, JSON_THROW_ON_ERROR)), 0, 32);
}

while ($running) {
    try {
        $report = $collector->collectOnce();
        $context = [
            'fetched_count' => $report->fetchedCount,
            'submitted_count' => $report->submittedCount,
            'new_round_count' => count($report->newRounds),
            'api_fetch_duration_ms' => $report->fetchDurationMilliseconds,
            'latest_age_seconds' => $report->latestAgeSeconds,
            'possible_gap_count' => count($report->gapSeconds),
            'source_behind_checkpoint' => $report->sourceBehindCheckpoint,
            'duplicate_observation_count' => $report->duplicateCount,
        ];

        if ($report->stale) {
            Logger::log('warning', 'Collector source data is stale or empty', $context);
        } elseif ($report->gapSeconds !== [] || $report->sourceBehindCheckpoint) {
            Logger::log('warning', 'Collector detected a possible history gap or source regression', $context);
        } else {
            Logger::log('info', 'Collector cycle completed', $context);
        }

        $researchReady = !$report->stale && !$report->sourceBehindCheckpoint && $report->observedRounds !== [];
        $observedAnalysis = $researchReady
            ? (new ColumnEngine())->analyze($report->observedRounds, count($report->observedRounds))
            : null;
        if ($report->stale) {
            Logger::log('warning', 'Research and Telegram result publication suspended because source data is stale');
            $bucket = intdiv(time(), 900);
            $publishUnavailableNotice(
                'source-stale:' . $config->tableId . ':' . $bucket,
                'roleta',
                'stale_source_snapshot'
            );
        }

        if ($researchReady && $telegram !== null && $telegramFormatter !== null) {
            $history = $repository->latestRounds($config->tableId, 5000);
            $cycleState = $cycleStateRepository->latest() ?? OperationalCycle::empty();
            $strategyLab = new StrategyLab();

            if (!$deploymentAnnouncementAttempted
                && preg_match('/\A[a-fA-F0-9]{7,64}\z/', $deploymentId) === 1) {
                $deploymentClaimKey = 'deployment-ready:' . strtolower($deploymentId);
                if ($deliveryLedger->claim($deploymentClaimKey, 'deployment_ready', [
                    'deployment_id' => strtolower($deploymentId),
                    'table_id' => $config->tableId,
                    'sample_size' => $observedAnalysis['sample_size'],
                ])) {
                    $telegram->publishHtml($telegramFormatter->deploymentReady(), $telegramFormatter->inlineKeyboard());
                    Logger::log('info', 'Deployment-ready Telegram announcement published');
                }
                $deploymentAnnouncementAttempted = true;
            }

            if ($cycleState['last_processed_round_id'] === null && $history !== []) {
                $baselineIndex = count($history) - 1;
                if ($report->newRounds !== []) {
                    foreach ($history as $index => $historyRound) {
                        if ($historyRound->roundId === $report->newRounds[0]->roundId) {
                            $baselineIndex = $index - 1;
                            break;
                        }
                    }
                }
                if ($baselineIndex >= 0) {
                    $baseline = array_slice($history, 0, $baselineIndex + 1);
                    $baseRound = $baseline[array_key_last($baseline)];
                    $validatedSelection = $strategyLab->validatedNextSelection($baseline);
                    $ranked = $validatedSelection['ranked_columns'] ?? null;
                    if ($validatedSelection === null) {
                        Logger::log('info', 'No automatic entry: OOS validation criteria not met', [
                            'history_round_count' => count($baseline),
                            'minimum_oos_trials' => 200,
                        ]);
                    }
                    $initialized = $operationalCycle->advance(OperationalCycle::empty(), $baseRound, $ranked);
                    $cycleState = $initialized['state'];
                    $cycleStateRepository->append($baseRound->roundId, $cycleState, $baseRound->settledAt);
                    if ($report->newRounds === []) {
                        foreach ($initialized['events'] as $event) {
                            if ($event['type'] === 'projection') {
                                $publishCycleMessage(
                                    'projection:' . $baseRound->roundId,
                                    'projection',
                                    $telegramFormatter->corvoProjection(
                                        $event['pending']['based_on_number'],
                                        $event['pending']['risk_columns'],
                                        $event['pending']['double_columns']
                                    )
                                );
                            }
                        }
                    }
                }
            }

            $latestOutcomeEvent = null;
            $latestCycleReportEvent = null;
            $latestProjectionEvent = null;
            foreach ($report->newRounds as $newRound) {
                $lastSettledAt = $cycleState['last_settled_at'] ?? null;
                if (is_string($lastSettledAt) && $newRound->settledAt <= new DateTimeImmutable($lastSettledAt)) {
                    continue;
                }
                $prefix = [];
                foreach ($history as $historyRound) {
                    if ($historyRound->settledAt <= $newRound->settledAt) {
                        $prefix[] = $historyRound;
                    }
                }
                if ($prefix === []) {
                    continue;
                }
                $validatedSelection = $strategyLab->validatedNextSelection($prefix);
                $ranked = $validatedSelection['ranked_columns'] ?? null;
                if ($validatedSelection === null) {
                    Logger::log('info', 'No automatic entry: OOS validation criteria not met', [
                        'history_round_count' => count($prefix),
                        'minimum_oos_trials' => 200,
                    ]);
                } else {
                    Logger::log('info', 'Automatic entry passed OOS validation', [
                        'strategy_id' => $validatedSelection['strategy_id'],
                        'oos_rounds' => $validatedSelection['oos_rounds'],
                        'modo_risco_lower_bound' => $validatedSelection['adjusted_lower_bounds']['modo_risco'],
                        'modo_duplo_lower_bound' => $validatedSelection['adjusted_lower_bounds']['modo_duplo'],
                    ]);
                }
                $gapDetected = false;
                $lastSettledAt = $cycleState['last_settled_at'] ?? null;
                if (is_string($lastSettledAt)) {
                    $gapDetected = ($newRound->settledAt->getTimestamp()
                        - (new DateTimeImmutable($lastSettledAt))->getTimestamp())
                        > max($config->gapThresholdSeconds, $config->staleAfterSeconds);
                }
                $transition = $operationalCycle->advance($cycleState, $newRound, $ranked, $gapDetected);
                $cycleState = $transition['state'];
                $cycleStateRepository->append($newRound->roundId, $cycleState, $newRound->settledAt);
                $isLatestNewRound = $newRound->roundId === $report->newRounds[array_key_last($report->newRounds)]->roundId;
                if ($isLatestNewRound && $validatedSelection === null && $cycleState['pending'] === null) {
                    $publishCycleMessage(
                        'analysis-wait:' . $newRound->roundId,
                        'analysis_wait',
                        $telegramFormatter->corvoAnalyzing($newRound->number)
                    );
                }
                foreach ($transition['events'] as $event) {
                    if (in_array($event['type'], ['direct', 'g1', 'red', 'g1_pending'], true)) {
                        $latestOutcomeEvent = $event;
                    } elseif ($event['type'] === 'cycle_report') {
                        $latestCycleReportEvent = $event;
                    } elseif ($event['type'] === 'projection') {
                        $latestProjectionEvent = $event;
                    }
                }
            }

            if ($report->newRounds !== []) {
                $suppressedBacklogCount = max(0, count($report->newRounds) - 1);
                if ($suppressedBacklogCount > 0) {
                    Logger::log('warning', 'Historical Telegram backlog suppressed; only latest observed round will be published', [
                        'suppressed_round_count' => $suppressedBacklogCount,
                        'published_round_id' => $report->newRounds[array_key_last($report->newRounds)]->roundId,
                    ]);
                }
                $latestNewRound = $report->newRounds[array_key_last($report->newRounds)];
                $eventsToPublish = array_values(array_filter([
                    $latestOutcomeEvent,
                    $latestCycleReportEvent,
                    $latestProjectionEvent,
                ], static fn (mixed $event): bool => is_array($event)));
                foreach ($eventsToPublish as $event) {
                    $eventRound = $event['round'] ?? $latestNewRound;
                    $roundKey = $eventRound->roundId;
                    if ($event['type'] === 'direct') {
                        $publishCycleMessage(
                            'direct:' . $roundKey,
                            'cycle_direct',
                            $telegramFormatter->corvoDirectWin(
                                $eventRound->number,
                                $eventRound->columnNo,
                                $cycleState['streak']
                            )
                        );
                    } elseif ($event['type'] === 'g1') {
                        $publishCycleMessage(
                            'g1:' . $roundKey,
                            'cycle_g1',
                            $telegramFormatter->corvoG1Win(
                                $eventRound->number,
                                $eventRound->columnNo,
                                $cycleState['streak']
                            )
                        );
                    } elseif ($event['type'] === 'red') {
                        $publishCycleMessage('red:' . $roundKey, 'cycle_red', $telegramFormatter->corvoRed());
                    } elseif ($event['type'] === 'cycle_report') {
                        $publishCycleMessage(
                            'report:' . $roundKey,
                            'cycle_report',
                            $telegramFormatter->corvoCycleReport($cycleState)
                        );
                    } elseif ($event['type'] === 'projection') {
                        $publishCycleMessage(
                            'projection:' . $roundKey,
                            'projection',
                            $telegramFormatter->corvoProjection(
                                $event['pending']['based_on_number'],
                                $event['pending']['risk_columns'],
                                $event['pending']['double_columns']
                            )
                        );
                    } elseif ($event['type'] === 'g1_pending') {
                        $publishCycleMessage(
                            'g1-pending:' . $roundKey,
                            'cycle_g1',
                            $telegramFormatter->corvoG1Pending(
                                $eventRound->number,
                                $eventRound->columnNo
                            )
                        );
                    } elseif ($event['type'] === 'gap_reset') {
                        Logger::log('warning', 'Pending cycle abandoned across a round-data gap; RED suppressed', [
                            'round_id' => $eventRound->roundId,
                        ]);
                    }
                }
            }
        }
    } catch (Throwable $exception) {
        $context = $telegramErrorContext($exception);
        if (property_exists($exception, 'statusCode')) {
            $context['http_status'] = $exception->statusCode;
        }
        Logger::log('error', 'Collector cycle failed; no synthetic results were generated', $context);
        $failureFingerprint = hash('sha256', get_class($exception) . '|' . ($context['http_status'] ?? ''));
        $publishUnavailableNotice(
            'collector-error:' . $config->tableId . ':' . $failureFingerprint . ':' . intdiv(time(), 900),
            'roleta',
            $exception instanceof TypeError
                ? 'TypeError:' . basename($exception->getFile()) . ':' . $exception->getLine()
                : get_class($exception)
        );
    }

    for ($second = 0; $second < $pollIntervalSeconds && $running; $second++) {
        sleep(1);
    }
}

Logger::log('info', 'Collector worker stopped');
