<?php

declare(strict_types=1);

$files = [
    'Support/Logger.php',
    'Http/Response.php',
    'Http/HealthController.php',
    'Infrastructure/Http/HttpResponse.php',
    'Infrastructure/Http/HttpTransport.php',
    'Infrastructure/Http/HttpTransportException.php',
    'Infrastructure/Http/HttpException.php',
    'Infrastructure/Http/StreamHttpTransport.php',
    'Infrastructure/Http/RetryingHttpClient.php',
    'Roulette/Domain/InvalidRoundDataException.php',
    'Roulette/Domain/Round.php',
    'Roulette/Domain/RoundParser.php',
    'Roulette/Source/RoundsSource.php',
    'Roulette/Source/EvolutionRoundsClient.php',
    'Persistence/RoundRepository.php',
    'Persistence/SupabaseRoundRepository.php',
    'Collector/CollectionReport.php',
    'Collector/RoundCollector.php',
    'Support/CollectorConfig.php',
];

foreach ($files as $file) {
    require_once __DIR__ . '/' . $file;
}
