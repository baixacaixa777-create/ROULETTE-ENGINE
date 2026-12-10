<?php

declare(strict_types=1);

$files = [
    'Support/Logger.php',
    'Support/DailyReportCalendar.php',
    'Roulette/Statistics/DailyCycleSummary.php',
    'Roulette/Statistics/PublicDeliveryAudit.php',
    'Roulette/Statistics/PublicDeliverySummary.php',
    'Http/Response.php',
    'Http/HealthController.php',
    'Http/AdminDashboardController.php',
    'Infrastructure/Http/HttpResponse.php',
    'Infrastructure/Http/HttpTransport.php',
    'Infrastructure/Http/HttpTransportException.php',
    'Infrastructure/Http/HttpException.php',
    'Infrastructure/Http/StreamHttpTransport.php',
    'Infrastructure/Http/RetryingHttpClient.php',
    'Roulette/Domain/InvalidRoundDataException.php',
    'Roulette/Domain/Round.php',
    'Roulette/Domain/RoundParser.php',
    'Roulette/Statistics/ColumnMapper.php',
    'Roulette/Statistics/PatternAnalyzer.php',
    'Roulette/Statistics/RiskEngine.php',
    'Roulette/Statistics/ValidationEngine.php',
    'Roulette/Statistics/ColumnEngine.php',
    'Roulette/Statistics/BacktestingEngine.php',
    'Roulette/Statistics/SimulationEngine.php',
    'Roulette/Statistics/PerformanceTracker.php',
    'Roulette/Statistics/StrategyLab.php',
    'Roulette/Statistics/OperationalCycle.php',
    'Roulette/Statistics/ResearchEvaluationEngine.php',
    'Roulette/Statistics/ColumnResearchService.php',
    'Roulette/Source/RoundsSource.php',
    'Roulette/Source/EvolutionRoundsClient.php',
    'Persistence/RoundRepository.php',
    'Persistence/SupabaseRoundRepository.php',
    'Persistence/SupabaseSimulationRepository.php',
    'Persistence/SupabaseDeliveryLedger.php',
    'Persistence/SupabaseCycleStateRepository.php',
    'Persistence/SupabaseDailyReportRepository.php',
    'Telegram/TelegramFormatter.php',
    'Telegram/TelegramNotificationGate.php',
    'Telegram/TelegramService.php',
    'Telegram/TelegramEventPublisher.php',
    'Telegram/DeliveryState.php',
    'Collector/CollectionReport.php',
    'Collector/RecoveryIntegrity.php',
    'Collector/RoundMonitor.php',
    'Collector/RoundCollector.php',
    'Support/CollectorConfig.php',
];

foreach ($files as $file) {
    require_once __DIR__ . '/' . $file;
}

if (getenv('COLLECTOR_E2E_MODE') === '1') {
    require_once dirname(__DIR__) . '/tests/E2E/WorkerFakeTransport.php';
}
