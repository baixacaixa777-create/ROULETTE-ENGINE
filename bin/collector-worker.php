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
$telegramEnabled = strtolower(trim(getenv('TELEGRAM_REPORTS_ENABLED') ?: 'false'));
if (!in_array($telegramEnabled, ['true', 'false', '1', '0', 'yes', 'no'], true)) {
    Logger::log('error', 'Telegram report setting is invalid; reports remain disabled');
} elseif (in_array($telegramEnabled, ['true', '1', 'yes'], true)) {
    $token = trim(getenv('TELEGRAM_BOT_TOKEN') ?: '');
    $chatId = trim(getenv('TELEGRAM_CHAT_ID') ?: '');
    if ($token !== '' && $chatId !== '') {
        $telegram = new TelegramService($httpClient, $token, $chatId);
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

        if ($telegram !== null && $report->newRounds !== []) {
            $latest = $report->newRounds[array_key_last($report->newRounds)];
            $analysis = (new ColumnEngine())->analyze($report->observedRounds, count($report->observedRounds));
            $counts = $analysis['column_counts'];
            $text = sprintf(
                "Immersive Roulette — resultado observado\nNúmero: %d | coluna: %s\nSnapshot da fonte: %d rodadas; colunas 1/2/3: %d/%d/%d; zero: %d.\nFrequências descritivas da janela recebida, não probabilidades futuras nem recomendações.",
                $latest->number,
                $latest->columnNo === null ? 'nenhuma (zero)' : (string) $latest->columnNo,
                $analysis['sample_size'],
                $counts[1],
                $counts[2],
                $counts[3],
                $analysis['zero_count']
            );
            try {
                $telegram->publishReport($text);
                Logger::log('info', 'Telegram descriptive report published', ['round_count' => count($report->newRounds)]);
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
    }

    for ($second = 0; $second < $config->intervalSeconds && $running; $second++) {
        sleep(1);
    }
}

Logger::log('info', 'Collector worker stopped');
