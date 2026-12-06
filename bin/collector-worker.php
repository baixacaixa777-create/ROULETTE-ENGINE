<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

use RouletteEngine\Collector\RoundCollector;
use RouletteEngine\Infrastructure\Http\RetryingHttpClient;
use RouletteEngine\Infrastructure\Http\StreamHttpTransport;
use RouletteEngine\Persistence\SupabaseRoundRepository;
use RouletteEngine\Roulette\Domain\RoundParser;
use RouletteEngine\Roulette\Source\EvolutionRoundsClient;
use RouletteEngine\Support\CollectorConfig;
use RouletteEngine\Support\Logger;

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
        ];

        if ($report->stale) {
            Logger::log('warning', 'Collector source data is stale or empty', $context);
        } elseif ($report->gapSeconds !== [] || $report->sourceBehindCheckpoint) {
            Logger::log('warning', 'Collector detected a possible history gap or source regression', $context);
        } else {
            Logger::log('info', 'Collector cycle completed', $context);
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
