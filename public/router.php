<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

use RouletteEngine\Http\HealthController;
use RouletteEngine\Http\AdminDashboardController;
use RouletteEngine\Http\Response;
use RouletteEngine\Infrastructure\Http\RetryingHttpClient;
use RouletteEngine\Infrastructure\Http\StreamHttpTransport;
use RouletteEngine\Persistence\SupabaseRoundRepository;
use RouletteEngine\Persistence\SupabaseSimulationRepository;
use RouletteEngine\Persistence\SupabaseCycleStateRepository;
use RouletteEngine\Persistence\SupabaseDailyReportRepository;
use RouletteEngine\Roulette\Domain\RoundParser;
use RouletteEngine\Roulette\Source\EvolutionRoundsClient;
use RouletteEngine\Support\Logger;

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';

if ($method !== 'GET'
    && !($method === 'HEAD' && $path === '/health')
    && !($method === 'POST' && $path === '/admin/research')) {
    header($path === '/health' ? 'Allow: GET, HEAD' : 'Allow: GET, POST');
    Response::json(405, ['status' => 'error', 'message' => 'Method not allowed']);
    return;
}

$controller = new HealthController();

if ($path === '/health') {
    $controller->health($method === 'HEAD');
    return;
}

if ($path === '/status') {
    $controller->status();
    return;
}

if ($path === '/admin' || $path === '/admin/research') {
    $repository = null;
    $simulationRepository = null;
    $cycleRepository = null;
    $dailyReportRepository = null;
    $dailyReportRepository = null;
    $source = null;
    $supabaseUrl = getenv('SUPABASE_URL') ?: '';
    $supabaseKey = getenv('SUPABASE_SERVICE_ROLE_KEY') ?: '';
    $tableId = getenv('ROULETTE_TABLE_ID') ?: '';
    $apiUrl = getenv('ROULETTE_API_URL') ?: '';
    $timeout = (int) (getenv('API_TIMEOUT_SECONDS') ?: 10);
    if ($tableId !== '' && $apiUrl !== '') {
        try {
            $source = new EvolutionRoundsClient(
                new RetryingHttpClient(new StreamHttpTransport($timeout)),
                $apiUrl,
                new RoundParser($tableId),
            );
        } catch (Throwable) {
            $source = null;
        }
    }
    if ($supabaseUrl !== '' && $supabaseKey !== '' && $tableId !== '') {
        try {
            $repository = new SupabaseRoundRepository(
                new RetryingHttpClient(new StreamHttpTransport($timeout)),
                $supabaseUrl,
                $supabaseKey,
            );
            $simulationRepository = new SupabaseSimulationRepository(
                new RetryingHttpClient(new StreamHttpTransport($timeout)),
                $supabaseUrl,
                $supabaseKey,
            );
            $cycleRepository = new SupabaseCycleStateRepository(
                new RetryingHttpClient(new StreamHttpTransport($timeout)),
                $supabaseUrl,
                $supabaseKey,
                $tableId,
            );
            $dailyReportRepository = new SupabaseDailyReportRepository(
                new RetryingHttpClient(new StreamHttpTransport($timeout)),
                $supabaseUrl,
                $supabaseKey,
                $tableId,
            );
            $dailyReportRepository = new SupabaseDailyReportRepository(
                new RetryingHttpClient(new StreamHttpTransport($timeout)),
                $supabaseUrl,
                $supabaseKey,
                $tableId,
            );
        } catch (Throwable) {
            $repository = null;
            $simulationRepository = null;
            $cycleRepository = null;
            $dailyReportRepository = null;
            $dailyReportRepository = null;
        }
    }
    $admin = new AdminDashboardController(
        getenv('ADMIN_DASHBOARD_TOKEN') ?: '',
        $repository,
        $simulationRepository,
        $source,
        $tableId,
        $cycleRepository,
        $dailyReportRepository,
    );
    if ($path === '/admin/research') {
        if ($method !== 'POST') {
            header('Allow: POST');
            Response::json(405, ['status' => 'error', 'message' => 'Method not allowed']);
            return;
        }
        $admin->evaluateResearch($_SERVER['HTTP_AUTHORIZATION'] ?? null);
    } else {
        $admin->show($_SERVER['HTTP_AUTHORIZATION'] ?? null);
    }
    return;
}

Response::json(404, ['status' => 'error', 'message' => 'Not found']);
Logger::log('warning', 'HTTP route not found', ['method' => $method, 'path' => $path]);
