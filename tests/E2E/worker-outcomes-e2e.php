<?php

declare(strict_types=1);

require __DIR__ . '/worker-e2e.php';

use RouletteEngine\Roulette\Statistics\OperationalCycle;
use RouletteEngine\Roulette\Domain\RoundParser;

foreach ([['direct', 1, 'awaiting_direct'], ['g1', 1, 'awaiting_g1'], ['red', 3, 'awaiting_g1']] as [$type, $number, $stage]) {
    $dir = sys_get_temp_dir() . '/corvo-outcome-' . bin2hex(random_bytes(8));
    mkdir($dir, 0700);
    try {
        $base = new DateTimeImmutable('2026-12-08T15:00:00Z');
        $fixture = [];
        for ($i = 0; $i <= 12; $i++) {
            $time = $base->modify('+' . (15 * $i) . ' seconds')->format(DATE_ATOM);
            $fixture[] = ['id' => 'case-round-' . $i, 'data' => [
                'table' => ['id' => 'e2e-table'], 'status' => 'Resolved',
                'result' => ['outcome' => ['number' => $i === 12 ? $number : ($i === 11 && $stage === 'awaiting_g1' ? 3 : ($i % 2 + 1))]],
                'startedAt' => $time, 'settledAt' => $time,
            ]];
        }
        $rounds = (new RoundParser('e2e-table'))->parseRecords($fixture);
        $previous = $rounds[11];
        $current = $rounds[12];
        $ack = $previous->settledAt->modify('+1 second')->format(DATE_ATOM);
        $state = OperationalCycle::applyInitialMilestone(OperationalCycle::empty(), $base->format(DATE_ATOM))['state'];
        $cycle = new OperationalCycle();
        if ($stage === 'awaiting_g1') {
            $origin = $rounds[10];
            $state = $cycle->advance($state, $origin, [1, 2])['state'];
            $state['pending']['recorded_at'] = $origin->settledAt->modify('+1 second')->format(DATE_ATOM);
            $transition = $cycle->advance($state, $previous, null);
            e2e_assert(array_column($transition['events'], 'type') === ['g1_pending'], 'Invalid G1 fixture');
            $state = $transition['state'];
        } else {
            $state = $cycle->advance($state, $previous, [1, 2])['state'];
        }
        $state['pending']['recorded_at'] = $ack;
        e2e_assert($state['pending']['stage'] === $stage, 'Invalid pending fixture');
        $seed = ['simulation_id' => 'seed-' . $type, 'table_id' => 'e2e-table',
            'created_at' => $ack, 'mode' => 'virtual_only', 'metrics' => [
                'evaluation_type' => 'corvo_operational_cycle',
                'based_on_settled_at' => $previous->settledAt->format(DATE_ATOM),
                'decision_acknowledged_at' => $ack, 'state' => $state,
            ]];
        file_put_contents($dir . '/supabase-state.json', json_encode([
            'api_calls' => 0, 'rounds' => [], 'runs' => [$seed], 'cycle_state' => null,
            'daily_cycle_reports' => [['table_id' => 'e2e-table', 'report_date' => '2026-12-07', 'delivery_state' => 'SENT']],
        ], JSON_THROW_ON_ERROR));
        file_put_contents($dir . '/rounds.json', json_encode($fixture, JSON_THROW_ON_ERROR));
        file_put_contents($dir . '/telegram-outbox.jsonl', '');
        $now = $current->settledAt->modify('+5 seconds')->format(DATE_ATOM);
        file_put_contents($dir . '/clock.json', json_encode(['now' => $now], JSON_THROW_ON_ERROR));
        $run = static function () use ($dir, $now): void {
            e2e_run_worker(dirname(__DIR__, 2), $dir, $now, 'https://e2e.api.invalid/rounds', 'https://e2e.telegram.invalid');
            e2e_assert(!str_contains($GLOBALS['lastWorkerOutput'], 'Collector cycle failed')
                && !str_contains($GLOBALS['lastWorkerOutput'], 'Operational cycle Telegram message failed'), 'Unexpected worker failure');
        };
        $read = static fn (): array => json_decode(file_get_contents($dir . '/supabase-state.json'), true, flags: JSON_THROW_ON_ERROR);
        $outbox = static fn (): array => array_map(static fn ($line) => json_decode($line, true, flags: JSON_THROW_ON_ERROR)['body']['text'], file($dir . '/telegram-outbox.jsonl', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES));
        $run();
        $saved = $read();
        $checkpoints = array_values(array_filter($saved['runs'], static fn ($r) => ($r['metrics']['evaluation_type'] ?? null) === 'corvo_operational_cycle' && ($r['metrics']['state']['last_processed_round_id'] ?? null) === 'case-round-12'));
        e2e_assert(count($checkpoints) === 1, "$type: expected one checkpoint");
        $events = $checkpoints[0]['metrics']['state']['last_events'];
        e2e_assert(count(array_filter($events, static fn ($e) => $e['type'] === $type && ($e['number'] ?? null) === $number)) === 1, "$type: incorrect recorded result");
        $messages = $outbox();
        $title = ['direct' => 'WIN DIRETO', 'g1' => 'WIN G1', 'red' => 'RED'][$type];
        $matching = array_values(array_filter($messages, static fn ($s) => str_contains($s, '<b>' . $title . '</b>')));
        e2e_assert(count($matching) === 1 && str_contains($matching[0], 'Número: <b>' . $number . '</b>'), "$type: missing/incorrect message");
        if ($type !== 'red') {
            e2e_assert(str_contains($matching[0], 'WINs acumulados: <b>1</b>'), "$type: incorrect daily count");
        } else {
            $reports = array_values(array_filter($messages, static fn ($s) => str_contains($s, '<b>RELATÓRIO APÓS RED</b>')));
            e2e_assert(count($reports) === 1 && str_contains($reports[0], 'REDs acumulados no dia: <b>1</b>') && str_contains($reports[0], 'Total de ciclos resolvidos: <b>1</b>'), 'red: missing/incorrect report');
        }
        $run();
        $after = $read();
        e2e_assert(array_values(array_filter($after['runs'], static fn ($r) => ($r['metrics']['evaluation_type'] ?? null) === 'corvo_operational_cycle')) === array_values(array_filter($saved['runs'], static fn ($r) => ($r['metrics']['evaluation_type'] ?? null) === 'corvo_operational_cycle'))
            && array_values(array_filter($outbox(), static fn ($s) => !str_contains($s, '<b>O CORVO ESTÁ DE OLHO!</b>'))) === array_values(array_filter($messages, static fn ($s) => !str_contains($s, '<b>O CORVO ESTÁ DE OLHO!</b>'))), "$type: restart duplicated or changed records/messages");
        echo "PASS: $type - checkpoint, message, daily count, restart.\n";
    } finally {
        foreach (glob($dir . '/*') ?: [] as $file) if (is_file($file)) unlink($file);
        rmdir($dir);
    }
}
