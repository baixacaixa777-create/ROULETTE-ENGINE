<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

use RouletteEngine\Collector\RoundCollector;
use RouletteEngine\Infrastructure\Http\HttpException;
use RouletteEngine\Infrastructure\Http\RetryingHttpClient;
use RouletteEngine\Infrastructure\Http\StreamHttpTransport;
use RouletteEngine\Persistence\SupabaseRoundRepository;
use RouletteEngine\Persistence\SupabaseDeliveryLedger;
use RouletteEngine\Persistence\SupabaseDailyReportRepository;
use RouletteEngine\Persistence\SupabaseCycleStateRepository;
use RouletteEngine\Roulette\Statistics\DailyCycleSummary;
use RouletteEngine\Support\DailyReportCalendar;
use RouletteEngine\Telegram\DeliveryState;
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

$e2eMode = getenv('COLLECTOR_E2E_MODE') === '1';
if ($e2eMode) {
    $e2eBootstrap = getenv('COLLECTOR_E2E_BOOTSTRAP');
    if (!is_string($e2eBootstrap) || $e2eBootstrap === '' || !is_file($e2eBootstrap)) {
        fwrite(STDERR, "E2E mode requires an existing COLLECTOR_E2E_BOOTSTRAP file.\n");
        exit(2);
    }
    require_once $e2eBootstrap;
}
$clock = static function (): DateTimeImmutable {
    if (getenv('COLLECTOR_E2E_MODE') === '1') {
        $directory = getenv('COLLECTOR_E2E_DIR');
        $configuredClockPath = getenv('COLLECTOR_E2E_CLOCK_FILE');
        $clockPath = is_string($configuredClockPath) && $configuredClockPath !== ''
            ? $configuredClockPath
            : (is_string($directory) && $directory !== '' ? $directory . DIRECTORY_SEPARATOR . 'clock.txt' : '');
        $value = $clockPath !== '' && is_file($clockPath) ? file_get_contents($clockPath) : false;
        $value = is_string($value) && trim($value) !== '' ? $value : getenv('COLLECTOR_E2E_NOW');
        if (!is_string($value) || trim($value) === '') {
            throw new RuntimeException('E2E clock requires COLLECTOR_E2E_NOW.');
        }
        return new DateTimeImmutable($value, new DateTimeZone('America/Sao_Paulo'));
    }
    return new DateTimeImmutable('now', new DateTimeZone('America/Sao_Paulo'));
};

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

$transport = $e2eMode
    ? new RouletteEngine\Tests\E2E\WorkerFakeTransport()
    : new StreamHttpTransport($config->timeoutSeconds);
$httpClient = new RetryingHttpClient(
    $transport,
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
        $dailyReportRepository = new SupabaseDailyReportRepository(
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
    $config->gapThresholdSeconds,
    $clock
);
$pollIntervalSeconds = min($config->intervalSeconds, 5);
$telegram = null;
$telegramFormatter = null;
$telegramEventPublisher = null;
$telegramHttpClient = $httpClient;
$dailyTelegramHttpClient = new RetryingHttpClient($transport, maxAttempts: 1, baseDelayMilliseconds: 0);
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
        if (($token !== '' && $chatId !== '') || ($e2eMode && getenv('TELEGRAM_REPORTS_ENABLED') === 'true')) {
        // Daily sends are non-idempotent and must never be retried after an ambiguous response.
        $telegram = new TelegramService($dailyTelegramHttpClient, $token, $chatId);
        try {
            $telegramFormatter = new TelegramFormatter(
                trim(getenv('TELEGRAM_STATISTICS_URL') ?: ''),
                trim(getenv('TELEGRAM_METHODOLOGY_URL') ?: '')
            );
            // Event sends are non-idempotent: do not retry ambiguous requests.
            $eventHttpClient = new RetryingHttpClient(
                $transport,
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
    $context = [
        'error_type' => get_class($exception),
        'error_file' => basename($exception->getFile()),
        'error_line' => $exception->getLine(),
    ];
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
): ?array {
    if ($telegram === null || $telegramFormatter === null) {
        return null;
    }

    $key = 'cycle:' . $eventKey;

    try {
        if (!$deliveryLedger->claim(
            $key,
            $eventType,
            ['table_id' => getenv('ROULETTE_TABLE_ID') ?: '']
        )) {
            return null;
        }
    } catch (Throwable $exception) {
        Logger::log('error',
            'Operational delivery claim failed',
            $telegramErrorContext($exception));
        return null;
    }

    $receipt = [
        'status' => 'UNKNOWN',
        'message_id' => null,
        'acknowledged_at' => null,
    ];

    try {
        if ($visualEvent !== null
            && $telegramEventPublisher !== null) {
            $receipt = $telegramEventPublisher->publish(
                $visualEvent,
                $html,
                $telegramFormatter->inlineKeyboard(),
                $isCurrent
            );
        } else {
            $messageId = $telegram->publishHtml(
                $html,
                $telegramFormatter->inlineKeyboard()
            );

            if (is_int($messageId) && $messageId > 0) {
                $receipt = [
                    'status' => 'SENT',
                    'message_id' => $messageId,
                    'acknowledged_at' => (
                        new DateTimeImmutable(
                            'now', new DateTimeZone('UTC')
                        )
                    )->format('Y-m-d\TH:i:s.u\Z'),
                ];
            }
        }
    } catch (Throwable $exception) {
        Logger::log('error',
            'Operational cycle Telegram message failed',
            $telegramErrorContext($exception));
    }

    try {
        $deliveryLedger->recordOutcome($key, $receipt);
    } catch (Throwable $exception) {
        Logger::log('error',
            'Operational delivery receipt persistence failed',
            $telegramErrorContext($exception));
        return null;
    }

    Logger::log('info',
        'Operational delivery outcome recorded', [
            'event_key' => $key,
            'event_type' => $eventType,
            'status' => $receipt['status'],
            'message_id' => $receipt['message_id'],
            'acknowledged_at' => $receipt['acknowledged_at'],
        ]);

    return $receipt;
};

$sourceStillCurrent = static function (Round $base) use ($source, $config, $clock): bool {
    $observed = $source->fetch();
    $latest = $observed === [] ? null : $observed[array_key_last($observed)];
    return $latest instanceof Round
        && $latest->roundId === $base->roundId
        && max(0, $clock()->getTimestamp() - $latest->settledAt->getTimestamp()) <= $config->staleAfterSeconds;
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

$retryDelaySeconds = $pollIntervalSeconds;
while ($running) {
    $cycleStartedAt = hrtime(true);
    $cycleHealthy = false;
    $researchReady = false;
    try {
        // Daily close is deliberately before source collection: roleta API downtime
        // must not prevent yesterday's durable operational checkpoints being closed.
        $calendar = new DailyReportCalendar();
        $now = $clock();
        $closeDates = $calendar->missingDates($dailyReportRepository->closedDates(), $now);
        foreach ($closeDates as $closeDate) {
            $period = $calendar->period($closeDate);
            $states = $cycleStateRepository->checkpoints($period['start']->format(DATE_ATOM), $period['end']->format(DATE_ATOM));
            $summary = (new DailyCycleSummary())->summarize($closeDate, $states);
            // If no rounds were processed in the local day, preserve any pending cycle
            // state carried from before the window (do not fabricate counts).
            if ($states === []) {
                $before = $cycleStateRepository->checkpoints(
                    '1970-01-01T00:00:00+00:00',
                    $period['start']->format(DATE_ATOM)
                );
                $carry = $before === [] ? null : $before[array_key_last($before)];

                if (is_array($carry) && is_array($carry['pending'] ?? null)) {
                    $summary['pending_at_close'] = $carry['pending'];
                }
            }
            $dailyReportRepository->close($closeDate, $summary);
        }
        if ($telegram !== null && $telegramFormatter !== null) {
            try {
                foreach ($dailyReportRepository->reportsNeedingDelivery() as $dailyReport) {
                    $date = $dailyReport['date'];
                    $publicPeriod = $calendar->period($date);

                    $publicSummary = (new \RouletteEngine\Roulette\Statistics\PublicDeliverySummary())->summarize(
                        $date,
                        $cycleStateRepository->checkpoints(
                            $publicPeriod['start']->format(DATE_ATOM),
                            $publicPeriod['end']->format(DATE_ATOM)
                        )
                    );

                    if (!$dailyReportRepository->claim($date)) {
                        continue;
                    }
                    $state = DeliveryState::transition(DeliveryState::PENDING, DeliveryState::SENDING);
                    try {
                        $dailyMessageId = $telegram->publishHtml(
                            $telegramFormatter->publicDeliveryReport(
                                $date, $publicSummary
                            )
                        );

                        if (!is_int($dailyMessageId)
                            || $dailyMessageId < 1) {
                            throw new RuntimeException(
                                'Daily report delivery was not confirmed.'
                            );
                        }
                        if ($e2eMode) {
                            $outbox = getenv('COLLECTOR_E2E_DIR') . DIRECTORY_SEPARATOR . 'telegram-outbox.jsonl';
                            $deliveries = is_file($outbox) ? file($outbox, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [];
                            if (count($deliveries) === 0) {
                                throw new RuntimeException('Telegram transport returned without recording the simulated delivery.');
                            }
                        }
                        $dailyReportRepository->finish($date, DeliveryState::SENT);
                    } catch (Throwable $deliveryError) {
                        Logger::log('error', 'Daily report Telegram delivery failed', ['report_date' => $date] + $telegramErrorContext($deliveryError));
                        try {
                            $dailyReportRepository->finish($date, DeliveryState::UNKNOWN);
                        } catch (Throwable $finishError) {
                            Logger::log('error', 'Daily report delivery state could not be finalized', ['report_date' => $date] + $telegramErrorContext($finishError));
                        }
                    }
                }
            } catch (Throwable $dailyDeliveryError) {
                Logger::log('error', 'Daily report delivery pass failed; collection will continue', $telegramErrorContext($dailyDeliveryError));
            }
        }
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
        }

        $observedLatestId = $researchReady
            ? $report->observedRounds[array_key_last($report->observedRounds)]->roundId
            : null;
        if ($researchReady && $observedLatestId !== $lastAdaptiveSourceId) {
            $history = $repository->latestRounds($config->tableId, 5000);
            $cycleState = $cycleStateRepository->latest() ?? OperationalCycle::empty();
            $milestone = OperationalCycle::applyInitialMilestone(
                $cycleState,
                (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format(DateTimeImmutable::ATOM),
                $deploymentId !== '' ? $deploymentId : null
            );
            if (($milestone['applied'] ?? false) === true) {
                $cycleState = $cycleStateRepository->persistMilestone($milestone['state']);
                Logger::log('info', 'V3.1 milestone applied; daily counters start at zero', [
                    'table_id' => $config->tableId,
                    'boundary_round_id' => $cycleState['last_processed_round_id'] ?? null,
                    'boundary_settled_at' => $cycleState['last_settled_at'] ?? null,
                ]);
            } else {
                $cycleState = $milestone['state'];
            }
            $strategyLab = new StrategyLab(analysisWindowSize: 50);

            if ($telegram !== null && $telegramFormatter !== null && !$deploymentAnnouncementAttempted
                && preg_match('/\A[a-fA-F0-9]{7,64}\z/', $deploymentId) === 1) {
                try {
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
                } catch (Throwable $exception) {
                    // A nonessential notification must not prevent cycle recovery.
                    // The durable claim still prevents repeating an ambiguous send.
                    Logger::log('warning', 'Deployment-ready Telegram announcement failed', $telegramErrorContext($exception));
                }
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
                \RouletteEngine\Collector\RecoveryIntegrity::requirePendingContinuity($cycleState, true);
                $round = $history[$index];
                $isLatest = $index === array_key_last($history);
                $lastSettledAt = $cycleState['last_settled_at'] ?? null;
                $gapDetected = $cursorId !== null
                    && (!$cursorFound && $position === 0
                        || !is_string($lastSettledAt)
                        || !\RouletteEngine\Collector\RecoveryIntegrity::consecutiveInSnapshot(
                            $report->observedRounds,
                            $cursorId,
                            new DateTimeImmutable($lastSettledAt),
                            $round,
                        ));
                $selection = null;
                if ($isLatest && !$gapDetected) {
                    $selection = $strategyLab->adaptiveSelection(array_slice($history, 0, $index + 1));
                    if (!$sourceStillCurrent($round)) {
                        Logger::log('warning', 'Experimental projection suspended: source advanced or became stale');
                        $selection = null;
                    }
                }
                $transition = \RouletteEngine\Collector\RecoveryIntegrity::recordInconclusive(
                    $operationalCycle->advance($cycleState, $round, $selection, $gapDetected)
                );

                // Audit delivery independently of internal evaluation.
                $auditPending = $cycleState['pending'] ?? null;
                $auditBaseId = $auditPending['based_on_round_id'] ?? null;
                $auditStage = $auditPending['modes']['modo_duplo']['stage'] ?? null;
                $auditPrevious = $history[$index - 1] ?? null;

                $auditPreviousValid = $auditPrevious instanceof Round
                    && $auditPrevious->roundId ===
                        ($cycleState['last_processed_round_id'] ?? null);

                foreach ($transition['events'] as $auditIndex => $auditEvent) {
                    $auditType = $auditEvent['type'];

                    if (!in_array($auditType, [
                        'direct', 'g1_pending', 'g1', 'red',
                        'gap_reset', 'unverified_reset',
                    ], true)) {
                        continue;
                    }

                    if (($auditEvent['mode_id'] ?? 'modo_duplo') !== 'modo_duplo') {
                        continue;
                    }

                    $auditIsRetry = $auditStage === 'awaiting_g1';

                    $auditBase = $auditIsRetry
                        ? ($history[$index - 2] ?? null)
                        : $auditPrevious;

                    $auditFirst = $auditIsRetry
                        ? $auditPrevious : $round;

                    if (!$auditPreviousValid
                        || !$auditBase instanceof Round
                        || $auditBase->roundId !== $auditBaseId) {
                        $auditBase = null;
                        $auditFirst = null;
                    }

                    $auditProjectionKey = is_string($auditBaseId)
                        && $auditBaseId !== ''
                        ? 'cycle:projection:' . $auditBaseId
                        : null;

                    $auditRetryKey = $auditIsRetry && $auditPreviousValid
                        ? 'cycle:g1-pending:' .
                            $auditPrevious->roundId . ':modo_duplo'
                        : null;

                    try {
                        $auditProjection = $auditProjectionKey !== null
                            ? $deliveryLedger->outcome($auditProjectionKey)
                            : null;

                        $auditRetry = $auditRetryKey !== null
                            ? $deliveryLedger->outcome($auditRetryKey)
                            : null;

                        $publicAudit = \RouletteEngine\Roulette\Statistics\PublicDeliveryAudit::classify(
                            $auditType,
                            $auditProjection,
                            $auditFirst?->startedAt,
                            $auditRetry,
                            $auditIsRetry ? $round->startedAt : null,
                            $auditBase?->settledAt,
                            $auditFirst?->settledAt
                        );
                    } catch (Throwable $auditError) {
                        $publicAudit = [
                            'status' => 'INCONCLUSIVE',
                            'reason' => 'delivery_audit_failed',
                        ];

                        Logger::log('error',
                            'Public delivery audit failed',
                            ['round_id' => $round->roundId]
                            + $telegramErrorContext($auditError));
                    }

                    $publicAudit += [
                        'version' => 1,
                        'projection_key' => $auditProjectionKey,
                        'retry_key' => $auditRetryKey,
                        'based_on_round_id' => $auditBaseId,
                        'first_round_id' => $auditFirst?->roundId,
                    ];

                    $transition['events'][$auditIndex]['public_audit'] = $publicAudit;

                    foreach ($transition['state']['last_events'] as $storedIndex => $storedEvent) {
                        if (($storedEvent['type'] ?? null) === $auditType
                            && ($storedEvent['mode_id'] ?? null)
                                === ($auditEvent['mode_id'] ?? null)
                            && ($storedEvent['round_id'] ?? null) === $round->roundId) {
                            $transition['state']['last_events'][$storedIndex]['public_audit'] = $publicAudit;
                        }
                    }

                    Logger::log('info',
                        'Public delivery audit classified', [
                            'round_id' => $round->roundId,
                            'event_type' => $auditType,
                        ] + $publicAudit);
                }

                $cycleState = $cycleStateRepository->append($round->roundId, $transition['state'], $round->settledAt);
                $cursorId = $cycleState['last_processed_round_id'] ?? null;

                $dailyWinsForRound = static function (DateTimeImmutable $settledAt) use ($cycleStateRepository): int {
                    $eventDate = $settledAt->setTimezone(new DateTimeZone('America/Sao_Paulo'))->format('Y-m-d');
                    $period = (new DailyReportCalendar())->period($eventDate);
                    $summary = (new \RouletteEngine\Roulette\Statistics\PublicDeliverySummary())->summarize(
                        $eventDate,
                        $cycleStateRepository->checkpoints($period['start']->format(DATE_ATOM), $period['end']->format(DATE_ATOM))
                    );
                    $counts = is_array($summary['counts'] ?? null) ? $summary['counts'] : [];
                    return max(0, (int) ($counts['wins_direct'] ?? 0)) + max(0, (int) ($counts['wins_g1'] ?? 0));
                };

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

                    if ($modeOutcome
                        && ($event['public_audit']['status'] ?? null)
                            !== 'VERIFIED') {
                        Logger::log('info',
                            'Unverified public outcome suppressed', [
                                'round_id' => $roundKey,
                                'event_type' => $event['type'],
                                'audit_status' =>
                                    $event['public_audit']['status']
                                    ?? 'UNVERIFIED',
                            ]);
                        continue;
                    }

                    if ($event['type'] === 'direct') {
                        $totalWins = $dailyWinsForRound($eventRound->settledAt);
                        $publishCycleMessage('direct:' . $roundKey . ':' . $modeId, 'cycle_direct',
                            $telegramFormatter->corvoDirectWin($eventRound->number, $eventRound->columnNo, $totalWins),
                            'direct');
                    } elseif ($event['type'] === 'g1') {
                        $totalWins = $dailyWinsForRound($eventRound->settledAt);
                        $publishCycleMessage('g1:' . $roundKey . ':' . $modeId, 'cycle_g1',
                            $telegramFormatter->corvoG1Win($eventRound->number, $eventRound->columnNo, $totalWins),
                            'g1');
                    } elseif ($event['type'] === 'red') {
                        $publishCycleMessage('red:' . $roundKey . ':' . $modeId, 'cycle_red',
                            $telegramFormatter->corvoRed($eventRound->number, $eventRound->columnNo), 'red');
                    } elseif ($event['type'] === 'cycle_report') {
                        $verifiedRed = false;

                        foreach ($transition['events'] as $candidate) {
                            if (($candidate['type'] ?? null) === 'red'
                                && ($candidate['mode_id'] ?? null) === 'modo_duplo'
                                && ($candidate['public_audit']['status'] ?? null) === 'VERIFIED'
                                && ($candidate['round'] ?? $round)->roundId === $roundKey) {
                                $verifiedRed = true;
                                break;
                            }
                        }

                        if (!$verifiedRed) {
                            continue;
                        }

                        $eventDate = ($eventRound->settledAt)
                            ->setTimezone(new DateTimeZone('America/Sao_Paulo'))->format('Y-m-d');
                        $period = (new DailyReportCalendar())->period($eventDate);
                        $dailySummary = (new \RouletteEngine\Roulette\Statistics\PublicDeliverySummary())->summarize(
                            $eventDate,
                            $cycleStateRepository->checkpoints(
                                $period['start']->format(DATE_ATOM),
                                $period['end']->format(DATE_ATOM)
                            )
                        );

                        $publishCycleMessage(
                            'report:' . $roundKey,
                            'cycle_report',
                            $telegramFormatter->publicDeliveryReport(
                                $eventDate, $dailySummary, false
                            ),
                            'cycle_report'
                        );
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
        // A successful collection can contain stale data.
        // Keep polling normally without enabling stale projections.
        $cycleHealthy = true;
    } catch (Throwable $exception) {
        if ($e2eMode && !$exception instanceof HttpException) {
            throw $exception;
        }
        $context = $telegramErrorContext($exception);
        if (property_exists($exception, 'statusCode')) {
            $context['http_status'] = $exception->statusCode;
        }
        Logger::log('error', 'Collector cycle failed; no synthetic results were generated', $context);
        $cycleHealthy = false;
    }

    $previousDelaySeconds = $retryDelaySeconds;

    $retryDelaySeconds = $cycleHealthy
        ? $pollIntervalSeconds
        : min(300, max($pollIntervalSeconds, $retryDelaySeconds * 2));

    $cycleDurationMs = (int) round(
        (hrtime(true) - $cycleStartedAt) / 1000000
    );

    if (!$researchReady
        || $previousDelaySeconds !== $retryDelaySeconds
        || $cycleDurationMs > $pollIntervalSeconds * 1000) {
        Logger::log('info', 'Collector scheduling diagnostics', [
            'cycle_healthy' => $cycleHealthy,
            'research_ready' => $researchReady,
            'cycle_duration_ms' => $cycleDurationMs,
            'next_delay_seconds' => $retryDelaySeconds,
            'backoff_active' => !$cycleHealthy,
        ]);
    }
    if ($e2eMode) {
        $stopAfterCycles = filter_var(getenv('COLLECTOR_E2E_STOP_AFTER_CYCLES'), FILTER_VALIDATE_INT);
        $completedCycles = (int) (getenv('COLLECTOR_E2E_COMPLETED_CYCLES') ?: 0) + 1;
        if ($stopAfterCycles === false || $stopAfterCycles < 1) {
            throw new RuntimeException('E2E mode requires COLLECTOR_E2E_STOP_AFTER_CYCLES >= 1.');
        }
        putenv('COLLECTOR_E2E_COMPLETED_CYCLES=' . $completedCycles);
        if ($completedCycles >= $stopAfterCycles) {
            $running = false;
        }
        continue;
    }
    // Healthy cycles use a fixed start-to-start interval.
    // Failed cycles preserve the full exponential backoff.
    $waitNanoseconds = $retryDelaySeconds * 1000000000;

    if ($cycleHealthy) {
        $waitNanoseconds = max(
            0,
            $waitNanoseconds - (hrtime(true) - $cycleStartedAt)
        );
    }

    $deadline = hrtime(true) + $waitNanoseconds;

    while ($running && hrtime(true) < $deadline) {
        $remaining = max(0, $deadline - hrtime(true));
        usleep((int) min(250000, ceil($remaining / 1000)));
    }
}

Logger::log('info', 'Collector worker stopped');
