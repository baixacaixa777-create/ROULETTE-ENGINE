<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

use RouletteEngine\Collector\RoundCollector;
use RouletteEngine\Infrastructure\Http\RetryingHttpClient;
use RouletteEngine\Infrastructure\Http\StreamHttpTransport;
use RouletteEngine\Persistence\SupabaseRoundRepository;
use RouletteEngine\Roulette\Domain\RoundParser;
use RouletteEngine\Roulette\Statistics\ColumnEngine;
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

Logger::log('info', 'Collector worker started', [
    'table_id' => $config->tableId,
    'interval_seconds' => $config->intervalSeconds,
]);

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

        if ($telegram !== null && $telegramFormatter !== null && $report->newRounds !== []) {
            $latest = $report->newRounds[array_key_last($report->newRounds)];
            $analysis = (new ColumnEngine())->analyze($report->observedRounds, count($report->observedRounds));
            $counts = $analysis['column_counts'];
            $text = $telegramFormatter->observedResult(
                $latest->number,
                $latest->columnNo,
                $analysis['sample_size'],
                $counts,
                $analysis['zero_count']
            );
            try {
                $fingerprint = hash('sha256', implode('|', array_map(
                    static fn ($round): string => $round->roundId,
                    $report->newRounds
                )));
                if ($telegramGate->shouldPublish($fingerprint, $telegramMinimumInterval)) {
                    $telegram->publishHtml($text, $telegramFormatter->inlineKeyboard());
                    Logger::log('info', 'Telegram formatted observational report published', ['round_count' => count($report->newRounds)]);
                } else {
                    Logger::log('info', 'Telegram notification suppressed by duplicate/cooldown guard');
                }
            } catch (Throwable $exception) {
                Logger::log('error', 'Telegram report publication failed', ['error_type' => get_class($exception)]);
            }
        }
    } catch (Throwable $exception) {
        $context = ['error_type' => get_class($exception)];
        if (property_exists($exception, 'statusCode')) {
            $context['http_status'] = $exception->statusCode;
        }
        Logger::log('error', 'Collector cycle failed; no synthetic results were generated', $context);
        if ($telegram !== null && $telegramFormatter !== null) {
            $fingerprint = hash('sha256', 'api-unavailable|' . get_class($exception) . '|' . ($context['http_status'] ?? ''));
            if ($telegramGate->shouldPublish($fingerprint, $telegramMinimumInterval)) {
                try {
                    $telegram->publishHtml(
                        $telegramFormatter->apiUnavailable('a roleta', get_class($exception)),
                        $telegramFormatter->inlineKeyboard()
                    );
                } catch (Throwable $telegramException) {
                    Logger::log('error', 'Telegram API-unavailable notice failed', ['error_type' => get_class($telegramException)]);
                }
            }
        }
    }

    for ($second = 0; $second < $config->intervalSeconds && $running; $second++) {
        sleep(1);
    }
}

Logger::log('info', 'Collector worker stopped');
