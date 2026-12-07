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
use RouletteEngine\Roulette\Domain\Round;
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
use RouletteEngine\Telegram\TelegramEventPublisher;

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
$telegramEventPublisher = null;
$telegramGate = new TelegramNotificationGate();
$deploymentAnnouncementAttempted = false;
$lastAdaptiveSourceId = null;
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
            // Event sends are non-idempotent: do not retry ambiguous requests.
            $eventHttpClient = new RetryingHttpClient(
                new StreamHttpTransport(min($config->timeoutSeconds, 5)),
                maxAttempts: 1,
                baseDelayMilliseconds: 0
            );
            $telegramEventPublisher = new TelegramEventPublisher(
                new TelegramService($eventHttpClient, $token, $chatId),
                dirname(__DIR__) . '/assets/telegram/stickers',
                static function (string $stage, Throwable $exception): void {
                    $context = ['stage' => $stage, 'error_type' => get_class($exception)];
                    if ($exception instanceof HttpException && $exception->statusCode !== null) {
                        $context['http_status'] = $exception->statusCode;
                    }
                    Logger::log('warning', 'Telegram event visual action failed', $context);
                }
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

$publishCycleMessage = static function (
    string $eventKey,
    string $eventType,
    string $html,
    ?string $visualEvent = null,
    ?callable $isCurrent = null,
) use (
    $deliveryLedger,
    &$telegram,
    &$telegramFormatter,
    &$telegramEventPublisher,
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
            if ($visualEvent !== null && $telegramEventPublisher !== null) {
                $telegramEventPublisher->publish($visualEvent, $html, $telegramFormatter->inlineKeyboard(), $isCurrent);
            } else {
                $telegram->publishHtml($html, $telegramFormatter->inlineKeyboard());
            }
        }
    } catch (Throwable $exception) {
        Logger::log('error', 'Operational cycle Telegram message failed', $telegramErrorContext($exception));
    }
};

$sourceStillCurrent = static function (Round $base) use ($source, $config): bool {
    $observed = $source->fetch();
    $latest = $observed === [] ? null : $observed[array_key_last($observed)];
    return $latest instanceof Round
        && $latest->roundId === $base->roundId
        && max(0, time() - $latest->settledAt->getTimestamp()) <= $config->staleAfterSeconds;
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

        $observedLatestId = $researchReady
            ? $report->observedRounds[array_key_last($report->observedRounds)]->roundId
            : null;
        if ($researchReady && $observedLatestId !== $lastAdaptiveSourceId) {
            $history = $repository->latestRounds($config->tableId, 5000);
            $cycleState = $cycleStateRepository->latest() ?? OperationalCycle::empty();
            $strategyLab = new StrategyLab(analysisWindowSize: 50);

            if ($telegram !== null && $telegramFormatter !== null && !$deploymentAnnouncementAttempted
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

            if ($history === []) {
                throw new RuntimeException('Operational analysis requires persisted history.');
            }
            $sourceLatest = $report->observedRounds[array_key_last($report->observedRounds)];
            $historyLatest = $history[array_key_last($history)];
            if ($sourceLatest->roundId !== $historyLatest->roundId) {
                throw new RuntimeException('Source and persisted history are not synchronized.');
            }

            $cursorId = $cycleState['last_processed_round_id'] ?? null;
            $cursorTime = $cycleState['last_settled_at'] ?? null;
            if ($cursorId !== null && !is_string($cursorTime)) {
                throw new RuntimeException('Operational checkpoint is missing its settlement timestamp.');
            }
            $cursorFound = $cursorId === null;
            foreach ($history as $historyRound) {
                $cursorFound = $cursorFound || $historyRound->roundId === $cursorId;
            }
            $processIndices = [];
            if ($cursorId === null) {
                // Never create a prospective entry against a result already in the backlog.
                $processIndices[] = array_key_last($history);
            } else {
                $cursorDate = new DateTimeImmutable($cursorTime);
                foreach ($history as $index => $historyRound) {
                    if ($historyRound->settledAt > $cursorDate
                        || ($historyRound->settledAt == $cursorDate && strcmp($historyRound->roundId, $cursorId) > 0)) {
                        $processIndices[] = $index;
                    }
                }
            }
            if (count($processIndices) > 1) {
                Logger::log('warning', 'Historical backlog will not create retrospective projections', [
                    'backlog_round_count' => count($processIndices),
                ]);
            }
            foreach ($processIndices as $position => $index) {
                $round = $history[$index];
                $isLatest = $index === array_key_last($history);
                $lastSettledAt = $cycleState['last_settled_at'] ?? null;
                $gapDetected = (!$cursorFound && $position === 0)
                    || (is_string($lastSettledAt)
                        && ($round->settledAt->getTimestamp() - (new DateTimeImmutable($lastSettledAt))->getTimestamp())
                            > max($config->gapThresholdSeconds, $config->staleAfterSeconds));
                $selection = null;
                if ($isLatest && !$gapDetected) {
                    $selection = $strategyLab->adaptiveSelection(array_slice($history, 0, $index + 1));
                    if (!$sourceStillCurrent($round)) {
                        Logger::log('warning', 'Experimental projection suspended: source advanced or became stale');
                        $selection = null;
                    }
                }
                $transition = $operationalCycle->advance($cycleState, $round, $selection, $gapDetected);
                $cycleState = $cycleStateRepository->append($round->roundId, $transition['state'], $round->settledAt);
                $legacyTotals = is_array($cycleState['legacy_totals'] ?? null) ? $cycleState['legacy_totals'] : [];
                $totalWins = max(0, (int) ($cycleState['wins_direct'] ?? 0) - (int) ($legacyTotals['wins_direct'] ?? 0))
                    + max(0, (int) ($cycleState['wins_g1'] ?? 0) - (int) ($legacyTotals['wins_g1'] ?? 0));

                foreach ($transition['events'] as $event) {
                    $eventRound = $event['round'] ?? $round;
                    $roundKey = $eventRound->roundId;
                    $modeId = $event['mode_id'] ?? null;
                    if (in_array($event['type'], ['gap_reset', 'unverified_reset'], true)) {
                        Logger::log('warning', 'Pending cycle not settled: gap or missing timely decision confirmation', [
                            'round_id' => $roundKey,
                            'reason' => $event['type'],
                        ]);
                    }
                    $modeOutcome = in_array($event['type'], ['direct', 'g1', 'red', 'g1_pending'], true);
                    if (!$isLatest || $telegram === null || $telegramFormatter === null
                        || ($modeId !== null && $modeId !== 'modo_duplo')
                        || ($modeOutcome && $modeId !== 'modo_duplo')) {
                        continue;
                    }
                    if ($event['type'] === 'direct') {
                        $publishCycleMessage('direct:' . $roundKey . ':' . $modeId, 'cycle_direct',
                            $telegramFormatter->corvoDirectWin($eventRound->number, $eventRound->columnNo, $totalWins),
                            'direct');
                    } elseif ($event['type'] === 'g1') {
                        $publishCycleMessage('g1:' . $roundKey . ':' . $modeId, 'cycle_g1',
                            $telegramFormatter->corvoG1Win($eventRound->number, $eventRound->columnNo, $totalWins),
                            'g1');
                    } elseif ($event['type'] === 'red') {
                        $publishCycleMessage('red:' . $roundKey . ':' . $modeId, 'cycle_red',
                            $telegramFormatter->corvoRed($eventRound->number, $eventRound->columnNo), 'red');
                    } elseif ($event['type'] === 'cycle_report') {
                        $publishCycleMessage('report:' . $roundKey, 'cycle_report',
                            $telegramFormatter->corvoCycleReport($cycleState), 'cycle_report');
                    } elseif ($event['type'] === 'projection'
                        && array_keys($event['pending']['modes'] ?? []) === ['modo_duplo']
                        && $sourceStillCurrent($eventRound)) {
                        $publishCycleMessage('projection:' . $roundKey, 'projection',
                            $telegramFormatter->corvoProjection(
                                $event['pending']['based_on_number'],
                                $event['pending']['double_columns']
                            ), 'projection', static fn (): bool => $sourceStillCurrent($eventRound));
                    } elseif ($event['type'] === 'g1_pending' && $sourceStillCurrent($eventRound)) {
                        $publishCycleMessage('g1-pending:' . $roundKey . ':' . $modeId, 'cycle_g1',
                            $telegramFormatter->corvoG1Pending($eventRound->number, $eventRound->columnNo),
                            'g1_pending', static fn (): bool => $sourceStillCurrent($eventRound));
                    }
                }
                if ($isLatest && $selection !== null && $cycleState['pending'] === null
                    && $telegram !== null && $telegramFormatter !== null) {
                    $publishCycleMessage('analysis-wait:' . $round->roundId, 'analysis_wait',
                        $telegramFormatter->corvoAnalyzing($round->number));
                }
            }
            // Avoid reloading the full history on every poll. On a failed pass this
            // stays unchanged, so the next poll can recover a missed checkpoint.
            $lastAdaptiveSourceId = $sourceLatest->roundId;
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
