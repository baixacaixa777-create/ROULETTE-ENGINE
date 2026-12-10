<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/src/bootstrap.php';

function e2e_assert(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

/** @return list<array<string, mixed>> */
function e2e_daily_report_deliveries(string $outboxPath, string $expectedDate): array
{
    $lines = file($outboxPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines === false) {
        throw new RuntimeException('Unable to read simulated Telegram outbox.');
    }

    $deliveries = [];
    foreach ($lines as $line) {
        $delivery = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
        $text = is_array($delivery) && is_array($delivery['body'] ?? null)
            ? ($delivery['body']['text'] ?? null) : null;
        if (is_array($delivery)
            && strtoupper((string) ($delivery['method'] ?? '')) === 'POST'
            && str_ends_with((string) ($delivery['url'] ?? ''), '/sendMessage')
            && is_string($text)
            && str_contains($text, '🗓️ <b>RELATÓRIO DIÁRIO</b>')
            && str_contains($text, '<b>Data:</b> ' . $expectedDate)) {
            $deliveries[] = $delivery;
        }
    }

    return $deliveries;
}

function e2e_run_worker(string $root, string $dir, string $now, string $api, string $telegram, int $cycles = 1): void
{
    $env = array_merge($_ENV, [
        'COLLECTOR_E2E_MODE' => '1',
        'COLLECTOR_E2E_BOOTSTRAP' => __FILE__,
        'COLLECTOR_E2E_DIR' => $dir,
        'COLLECTOR_E2E_TELEGRAM_URL' => $telegram . '/bot-e2e-token',
        'COLLECTOR_E2E_NOW' => $now,
        'COLLECTOR_E2E_CLOCK_FILE' => $dir . DIRECTORY_SEPARATOR . 'clock.txt',
        'COLLECTOR_E2E_STOP_AFTER_CYCLES' => (string) $cycles,
        'COLLECTOR_E2E_COMPLETED_CYCLES' => '0',
        'COLLECTOR_ENABLED' => 'true',
        'ROULETTE_API_URL' => $api,
        'ROULETTE_TABLE_ID' => 'e2e-table',
        'SUPABASE_URL' => 'https://e2e.supabase.invalid',
        'SUPABASE_SERVICE_ROLE_KEY' => 'e2e-only-not-a-secret',
        'TELEGRAM_REPORTS_ENABLED' => 'true',
        'TELEGRAM_BOT_TOKEN' => 'e2e-token',
        'TELEGRAM_CHAT_ID' => 'e2e-chat',
        'RENDER_GIT_COMMIT' => '',
        'COLLECTOR_INTERVAL_SECONDS' => '1',
        'COLLECTOR_STALE_AFTER_SECONDS' => '180',
        'TELEGRAM_MIN_INTERVAL_SECONDS' => '1',
    ]);
    file_put_contents($dir . DIRECTORY_SEPARATOR . 'clock.txt', $now);
    $process = proc_open([PHP_BINARY, '-d', 'memory_limit=128M', $root . '/bin/collector-worker.php'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, $env);
    if (!is_resource($process)) {
        throw new RuntimeException('Could not start E2E worker process.');
    }
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($process);
    $GLOBALS['lastWorkerOutput'] = $stdout . $stderr;
    if ($exit !== 0) {
        throw new RuntimeException("E2E worker exited $exit. stdout=$stdout stderr=$stderr");
    }
    if ($stdout !== '') {
        fwrite(STDOUT, $stdout);
    }
    if ($stderr !== '') {
        fwrite(STDERR, $stderr);
    }
}

function e2e_fixture(string $dir): void
{
    $rounds = [];
    $base = new DateTimeImmutable('2026-12-07T23:57:00-03:00');
    for ($i = 0; $i < 12; $i++) {
        $number = $i % 2 === 0 ? 1 : 2;
        $rounds[] = [
            'id' => 'e2e-round-' . $i,
            'data' => [
                'table' => ['id' => 'e2e-table'],
                'status' => 'Resolved',
                'result' => ['outcome' => [
                    'number' => $number,
                    'color' => $number === 1 ? 'red' : 'black',
                    'type' => $number === 1 ? 'odd' : 'even',
                ]],
                'startedAt' => $base->modify('+' . ($i * 15) . ' seconds')->format(DATE_ATOM),
                'settledAt' => $base->modify('+' . ($i * 15) . ' seconds')->format(DATE_ATOM),
            ],
        ];
    }
    file_put_contents($dir . '/rounds.json', json_encode($rounds, JSON_THROW_ON_ERROR));
}

if (PHP_SAPI === 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'roulette-worker-e2e-' . bin2hex(random_bytes(8));
    mkdir($dir, 0700, true);
    try {
        file_put_contents($dir . '/supabase-state.json', json_encode([
            'api_calls' => 0, 'rounds' => [], 'daily_cycle_reports' => [], 'cycle_state' => null,
            'runs' => array_map(static function (int $i): array {
                $number = $i + 1;
                return [
                    'simulation_id' => sprintf('e2e-cycle-%02d', $i),
                    'table_id' => 'e2e-table',
                    'created_at' => sprintf('2026-12-07T12:%02d:00Z', $i),
                    'mode' => 'virtual_only',
                    'metrics' => [
                        'evaluation_type' => 'corvo_operational_cycle',
                        'based_on_settled_at' => sprintf('2026-12-07T12:%02d:00Z', $i),
                        'state' => [
                            'last_processed_round_id' => 'e2e-round-' . $number,
                            'last_settled_at' => sprintf('2026-12-07T12:%02d:00Z', $i),
                            'last_events' => [['type' => 'direct', 'mode_id' => 'modo_duplo']],
                            'pending' => null,
                        ],
                    ],
                ];
            }, range(0, 11)),
        ], JSON_THROW_ON_ERROR));
        file_put_contents($dir . '/telegram-outbox.jsonl', '');
        e2e_fixture($dir);
        file_put_contents($dir . '/clock.txt', '2026-12-08T00:00:10-03:00');
        file_put_contents($dir . '/clock.json', json_encode(['now' => '2026-12-08T00:00:10-03:00'], JSON_THROW_ON_ERROR));
        $api = 'https://e2e.api.invalid/rounds';
        $telegram = 'https://e2e.telegram.invalid';
        e2e_run_worker(dirname(__DIR__, 2), $dir, '2026-12-08T00:00:10-03:00', $api, $telegram);

        $state = json_decode((string) file_get_contents($dir . '/supabase-state.json'), true, flags: JSON_THROW_ON_ERROR);
        e2e_assert(count($state['daily_cycle_reports']) === 1, 'Expected one persisted daily close; got ' . count($state['daily_cycle_reports']) . '; worker state=' . json_encode($state, JSON_UNESCAPED_SLASHES));
        $report = $state['daily_cycle_reports'][0];
        e2e_assert($report['report_date'] === '2026-12-07', 'Close date must use America/Sao_Paulo.');
        e2e_assert((int) $report['resolved'] === 12, 'Daily resolved-round count is incorrect: ' . json_encode($report));
        $dailyDeliveries = e2e_daily_report_deliveries($dir . '/telegram-outbox.jsonl', '2026-12-07');
        e2e_assert(count($dailyDeliveries) === 1, 'Expected one simulated daily report delivery; got ' . count($dailyDeliveries) . '; report=' . json_encode($report) . '; worker output=' . ($GLOBALS['lastWorkerOutput'] ?? ''));
        $dailyText = (string) ($dailyDeliveries[0]['body']['text'] ?? '');
        // Internal statistics remain unchanged.
        e2e_assert(
            (int) ($report['counts']['wins_direct'] ?? 0) === 12,
            'Internal direct results must be preserved.'
        );

        // Legacy results have no confirmed publication receipt.
        $expectedGroups = [
            '🛡 Publicação comprovada' => 0,
            '⚪ Publicação não comprovada' => 12,
            '⚠️ Auditoria inconclusiva' => 0,
        ];

        foreach ($expectedGroups as $label => $wins) {
            $expected = '<b>' . $label . "</b>\n"
                . '✅ WIN DIRETO: ' . $wins . "\n"
                . "✅ WIN G1: 0\n"
                . "❌ REDs: 0\n"
                . "Primeiras rodadas sem acerto: 0\n"
                . "Interrupções: 0\n";

            e2e_assert(
                substr_count($dailyText, $expected) === 1,
                'Incorrect public audit group: ' . $label
                    . '; report=' . $dailyText
            );
        }

        e2e_assert(
            str_contains(
                $dailyText,
                'Avaliações teóricas, não lucros reais.'
            ),
            'Public report must identify theoretical results.'
        );

        fwrite(STDOUT,
            "PASS: audited daily report preserves legacy results without claiming confirmed publication.\n"
        );

        e2e_assert($report['delivery_state'] === 'SENT', 'Daily report delivery state must be SENT after Telegram confirms it.');

        e2e_run_worker(dirname(__DIR__, 2), $dir, '2026-12-08T00:01:00-03:00', $api, $telegram);
        $afterRestart = json_decode((string) file_get_contents($dir . '/supabase-state.json'), true, flags: JSON_THROW_ON_ERROR);
        e2e_assert(count($afterRestart['daily_cycle_reports']) === 1, 'Restart duplicated the durable daily report.');
        e2e_assert(count(e2e_daily_report_deliveries($dir . '/telegram-outbox.jsonl', '2026-12-07')) === 1, 'Restart duplicated Telegram daily report delivery.');


        // A successful but stale source must not activate backoff.
        $staleNow = '2026-12-08T00:05:00-03:00';
        $previousClock = file_get_contents($dir . '/clock.json');
        $previousOutbox = file_get_contents(
            $dir . '/telegram-outbox.jsonl'
        );

        file_put_contents(
            $dir . '/clock.json',
            json_encode(['now' => $staleNow], JSON_THROW_ON_ERROR)
        );

        e2e_run_worker(
            dirname(__DIR__, 2), $dir,
            $staleNow, $api, $telegram, 3
        );

        $diagnostics = [];

        foreach (explode("\n", $GLOBALS['lastWorkerOutput']) as $line) {
            $entry = json_decode($line, true);

            if (($entry['message'] ?? null)
                === 'Collector scheduling diagnostics') {
                $diagnostics[] = $entry['context'];
            }
        }

        e2e_assert(
            count($diagnostics) === 3,
            'Expected three stale scheduling diagnostics.'
        );

        foreach ($diagnostics as $diagnostic) {
            e2e_assert(
                $diagnostic['cycle_healthy'] === true
                && $diagnostic['research_ready'] === false
                && $diagnostic['next_delay_seconds'] === 1
                && $diagnostic['backoff_active'] === false,
                'Stale source must keep polling without live analysis.'
            );
        }

        e2e_assert(
            file_get_contents($dir . '/telegram-outbox.jsonl')
                === $previousOutbox,
            'Stale source generated unexpected publications.'
        );

        file_put_contents(
            $dir . '/clock.json', $previousClock
        );

        fwrite(STDOUT,
            "PASS: stale source keeps normal polling without public projections.\n"
        );

        // Silent Auto Recovery: two failed cycles.
        $offline = $afterRestart;
        $offline['api_503_remaining'] = 6;

        $outboxBefore = file_get_contents(
            $dir . '/telegram-outbox.jsonl'
        );

        file_put_contents(
            $dir . '/supabase-state.json',
            json_encode($offline, JSON_THROW_ON_ERROR)
        );

        e2e_run_worker(
            dirname(__DIR__, 2), $dir,
            '2026-12-08T00:01:00-03:00',
            $api, $telegram, 2
        );

        $failed = json_decode(
            file_get_contents($dir . '/supabase-state.json'),
            true, flags: JSON_THROW_ON_ERROR
        );

        e2e_assert(
            $failed['api_503_remaining'] === 0,
            'HTTP 503 fixture was not exhausted.'
        );

        e2e_assert(
            substr_count($GLOBALS['lastWorkerOutput'],
                'Collector cycle failed; no synthetic results were generated') === 2,
            'Expected two failed collector cycles.'
        );

        e2e_assert(
            $failed['rounds'] === $afterRestart['rounds']
            && $failed['runs'] === $afterRestart['runs'],
            'Outage modified history or operational checkpoints.'
        );

        e2e_assert(
            file_get_contents($dir . '/telegram-outbox.jsonl') === $outboxBefore,
            'Outage generated unexpected Telegram messages.'
        );

        fwrite(STDOUT, "PASS: silent outage, history and checkpoints preserved.\n");

        // Two failed cycles followed by recovery in the same process.
        $failed['api_503_remaining'] = 6;

        file_put_contents(
            $dir . '/supabase-state.json',
            json_encode($failed, JSON_THROW_ON_ERROR)
        );

        $rounds = json_decode(
            file_get_contents($dir . '/rounds.json'),
            true, flags: JSON_THROW_ON_ERROR
        );

        $newRound = $rounds[array_key_last($rounds)];
        $newRound['id'] = 'e2e-recovery-round';
        $newRound['data']['startedAt'] = '2026-12-08T00:01:10-03:00';
        $newRound['data']['settledAt'] = '2026-12-08T00:01:10-03:00';
        $rounds[] = $newRound;

        file_put_contents(
            $dir . '/rounds.json',
            json_encode($rounds, JSON_THROW_ON_ERROR)
        );

        file_put_contents(
            $dir . '/clock.json',
            json_encode(['now' => '2026-12-08T00:01:15-03:00'], JSON_THROW_ON_ERROR)
        );

        e2e_run_worker(
            dirname(__DIR__, 2), $dir,
            '2026-12-08T00:01:15-03:00',
            $api, $telegram, 3
        );

        $recovered = json_decode(
            file_get_contents($dir . '/supabase-state.json'),
            true, flags: JSON_THROW_ON_ERROR
        );

        e2e_assert(
            $recovered['api_503_remaining'] === 0,
            'Recovery did not exhaust the outage.'
        );

        e2e_assert(
            substr_count($GLOBALS['lastWorkerOutput'],
                'Collector cycle failed; no synthetic results were generated') === 2
            && str_contains($GLOBALS['lastWorkerOutput'],
                'Collector cycle completed'),
            'Worker did not recover within the same process.'
        );

        $oldIds = array_column($afterRestart['rounds'], 'round_id');
        $newIds = array_column($recovered['rounds'], 'round_id');

        e2e_assert(
            array_diff($oldIds, $newIds) === []
            && count($newIds) === count($oldIds) + 1
            && in_array('e2e-recovery-round', $newIds, true),
            'Recovery failed to persist the new round or preserve history.'
        );

        e2e_assert(
            count($recovered['daily_cycle_reports']) === 1
            && count(e2e_daily_report_deliveries(
                $dir . '/telegram-outbox.jsonl', '2026-12-07'
            )) === 1,
            'Recovery duplicated the daily report.'
        );

        fwrite(STDOUT, "PASS: HTTP 503 automatic recovery, new round persisted, history preserved.\n");


        // Large checkpoint history under production PHP memory limit.
        $volumeCount = 1501;
        $volumeRows = [];
        $base = new DateTimeImmutable('2026-12-07T03:00:00Z');
        $largePayload = str_repeat('x', 8192);

        for ($i = 0; $i < $volumeCount; $i++) {
            $timestamp = $base->modify(
                '+' . ($i * 40) . ' seconds'
            )->format('Y-m-d\TH:i:s.u\Z');

            $id = sprintf('volume-round-%06d', $i);
            $type = ['direct', 'g1', 'red'][$i % 3];

            $volumeRows[] = [
                'simulation_id' => sprintf('volume-%06d', $i),
                'table_id' => 'e2e-table',
                'created_at' => $timestamp,
                'mode' => 'virtual_only',
                'metrics' => [
                    'evaluation_type' => 'corvo_operational_cycle',
                    'based_on_settled_at' => $timestamp,
                    'state' => [
                        'last_processed_round_id' => $id,
                        'last_settled_at' => $timestamp,
                        'last_events' => [
                            [
                                'type' => $type,
                                'mode_id' => 'modo_duplo',
                            ],
                        ],
                        'pending' => null,
                        'last_analysis' => $largePayload,
                    ],
                ],
            ];
        }

        file_put_contents(
            $dir . '/supabase-state.json',
            json_encode([
                'api_calls' => 0,
                'rounds' => [],
                'runs' => $volumeRows,
                'daily_cycle_reports' => [],
                'cycle_state' => null,
                'api_503_remaining' => 3,
            ], JSON_THROW_ON_ERROR)
        );

        unset($volumeRows, $largePayload);

        file_put_contents($dir . '/telegram-outbox.jsonl', '');

        file_put_contents(
            $dir . '/clock.json',
            json_encode([
                'now' => '2026-12-08T00:00:10-03:00',
            ], JSON_THROW_ON_ERROR)
        );

        e2e_run_worker(
            dirname(__DIR__, 2), $dir,
            '2026-12-08T00:00:10-03:00',
            $api, $telegram
        );

        $volumeState = json_decode(
            file_get_contents($dir . '/supabase-state.json'),
            true, flags: JSON_THROW_ON_ERROR
        );

        e2e_assert(
            count($volumeState['daily_cycle_reports']) === 1,
            'Volume test: daily report missing.'
        );

        $volumeReport = $volumeState['daily_cycle_reports'][0];

        e2e_assert(
            (int) $volumeReport['resolved'] === $volumeCount,
            'Volume test: checkpoint pagination lost records.'
        );

        e2e_assert(
            (int) $volumeReport['counts']['wins_direct'] === 501
            && (int) $volumeReport['counts']['wins_g1'] === 500
            && (int) $volumeReport['counts']['losses'] === 500,
            'Volume test: incorrect aggregated statistics.'
        );

        e2e_assert(
            count($volumeState['runs']) === $volumeCount,
            'Volume test: history changed.'
        );

        fwrite(STDOUT,
            "PASS: 1501 checkpoints, complete pagination, "
            . "exact statistics, worker memory limit 128M.\n"
        );

        fwrite(STDOUT, "PASS: real worker daily close, Sao Paulo date, report statistics, simulated Telegram, restart idempotency.\n");
    } finally {
        foreach (glob($dir . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
            if (is_file($file)) unlink($file);
        }
        rmdir($dir);
    }
}
