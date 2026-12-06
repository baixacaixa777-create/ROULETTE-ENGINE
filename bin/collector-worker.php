<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

use RouletteEngine\Collector\RoundCollector;
use RouletteEngine\Infrastructure\Http\HttpException;
use RouletteEngine\Infrastructure\Http\RetryingHttpClient;
use RouletteEngine\Infrastructure\Http\StreamHttpTransport;
use RouletteEngine\Persistence\SupabaseRoundRepository;
use RouletteEngine\Persistence\SupabaseDeliveryLedger;
use RouletteEngine\Roulette\Domain\RoundParser;
use RouletteEngine\Roulette\Statistics\ColumnEngine;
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
$collector = new RoundCollector(
    $source,
    $repository,
    $config->tableId,
    $config->staleAfterSeconds,
    $config->gapThresholdSeconds
);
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

Logger::log('info', 'Collector worker started', [
    'table_id' => $config->tableId,
    'interval_seconds' => $config->intervalSeconds,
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
                'a coleta da roleta',
                'stale_source_snapshot'
            );
        }

        if ($researchReady && $telegram !== null && $telegramFormatter !== null && $report->newRounds !== []) {
            $latest = $report->newRounds[array_key_last($report->newRounds)];
            $counts = $observedAnalysis['column_counts'];
            $text = $telegramFormatter->observedResult(
                $latest->number,
                $latest->columnNo,
                $observedAnalysis['sample_size'],
                $counts,
                $observedAnalysis['zero_count']
            );
            try {
                $claimKey = 'observed-round:' . $config->tableId . ':' . $latest->roundId;
                if ($deliveryLedger->claim($claimKey, 'observed_round', [
                    'round_id' => $latest->roundId,
                    'sample_size' => $observedAnalysis['sample_size'],
                ]) && $telegramGate->shouldPublish($claimKey, $telegramMinimumInterval)) {
                    $telegram->publishHtml($text, $telegramFormatter->inlineKeyboard());
                    Logger::log('info', 'Telegram formatted observational report published', ['round_count' => count($report->newRounds)]);
                } else {
                    Logger::log('info', 'Telegram notification suppressed by duplicate/cooldown guard');
                }
            } catch (Throwable $exception) {
                Logger::log('error', 'Telegram report publication failed', ['error_type' => get_class($exception)]);
            }
        }

        if ($researchReady && $report->newRounds !== [] && $telegram !== null && $telegramFormatter !== null) {
            try {
                $history = $repository->latestRounds($config->tableId, 5000);
                if ($history !== []) {
                    $latest = $history[array_key_last($history)];
                    $selections = (new StrategyLab())->nextSelections($history);
                    $strategies = [];
                    foreach ($selections as $strategyId => $selection) {
                        $ranked = $selection['ranked_columns'];
                        $strategies[$strategyId] = [
                            'hypothesis' => $selection['hypothesis'],
                            'modes' => [
                                'modo_risco' => $ranked === null ? null : array_slice($ranked, 0, 1),
                                'modo_duplo' => $ranked === null ? null : array_slice($ranked, 0, 2),
                            ],
                        ];
                    }
                    $projection = [
                        'based_on_round_id' => $latest->roundId,
                        'interpretation' => 'Projeção algorítmica por hipótese; OOS n/d até a avaliação walk-forward persistida.',
                        'strategies' => $strategies,
                    ];
                    $projectionKey = 'projection:' . $config->tableId . ':' . $latest->roundId;
                    if ($deliveryLedger->claim($projectionKey, 'projection', [
                        'round_id' => $projection['based_on_round_id'],
                        'strategies' => $strategies,
                    ])) {
                        $telegram->publishHtml(
                            $telegramFormatter->researchProjection($projection),
                            $telegramFormatter->inlineKeyboard()
                        );
                    }
                }
            } catch (Throwable $exception) {
                Logger::log('error', 'Research projection generation or publication failed', [
                    'error_type' => get_class($exception),
                ]);
            }
        }

        if (!$deploymentAnnouncementAttempted && $researchReady && $observedAnalysis !== null
            && $telegram !== null && $telegramFormatter !== null
            && preg_match('/\A[a-fA-F0-9]{7,64}\z/', $deploymentId) === 1) {
            try {
                $deploymentClaimKey = 'deployment-ready:' . strtolower($deploymentId);
                $claimed = $deliveryLedger->claim($deploymentClaimKey, 'deployment_ready', [
                    'deployment_id' => strtolower($deploymentId),
                    'table_id' => $config->tableId,
                    'sample_size' => $observedAnalysis['sample_size'],
                ]);
                if ($claimed) {
                    $telegram->publishHtml($telegramFormatter->deploymentReady(), $telegramFormatter->inlineKeyboard());
                    Logger::log('info', 'Deployment-ready Telegram announcement published');
                }
                $deploymentAnnouncementAttempted = true;
            } catch (Throwable $exception) {
                Logger::log('error', 'Deployment-ready announcement failed', telegramErrorContext($exception));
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
            'a coleta da roleta',
            get_class($exception)
        );
    }

    for ($second = 0; $second < $config->intervalSeconds && $running; $second++) {
        sleep(1);
    }
}

Logger::log('info', 'Collector worker stopped');
