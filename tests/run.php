<?php

declare(strict_types=1);

use RouletteEngine\Collector\RoundCollector;
use RouletteEngine\Collector\RoundMonitor;
use RouletteEngine\Http\AdminDashboardController;
use RouletteEngine\Infrastructure\Http\HttpException;
use RouletteEngine\Infrastructure\Http\HttpResponse;
use RouletteEngine\Infrastructure\Http\HttpTransport;
use RouletteEngine\Infrastructure\Http\HttpTransportException;
use RouletteEngine\Infrastructure\Http\RetryingHttpClient;
use RouletteEngine\Persistence\RoundRepository;
use RouletteEngine\Persistence\SupabaseRoundRepository;
use RouletteEngine\Persistence\SupabaseSimulationRepository;
use RouletteEngine\Persistence\SupabaseDeliveryLedger;
use RouletteEngine\Persistence\SupabaseCycleStateRepository;
use RouletteEngine\Roulette\Statistics\ColumnResearchService;
use RouletteEngine\Roulette\Domain\InvalidRoundDataException;
use RouletteEngine\Roulette\Domain\Round;
use RouletteEngine\Roulette\Domain\RoundParser;
use RouletteEngine\Roulette\Source\EvolutionRoundsClient;
use RouletteEngine\Roulette\Source\RoundsSource;
use RouletteEngine\Roulette\Statistics\BacktestingEngine;
use RouletteEngine\Roulette\Statistics\ColumnEngine;
use RouletteEngine\Roulette\Statistics\ColumnMapper;
use RouletteEngine\Roulette\Statistics\PatternAnalyzer;
use RouletteEngine\Roulette\Statistics\PerformanceTracker;
use RouletteEngine\Roulette\Statistics\RiskEngine;
use RouletteEngine\Roulette\Statistics\ResearchEvaluationEngine;
use RouletteEngine\Roulette\Statistics\SimulationEngine;
use RouletteEngine\Roulette\Statistics\StrategyLab;
use RouletteEngine\Roulette\Statistics\OperationalCycle;
use RouletteEngine\Roulette\Statistics\ValidationEngine;
use RouletteEngine\Telegram\TelegramService;
use RouletteEngine\Telegram\TelegramFormatter;
use RouletteEngine\Telegram\TelegramNotificationGate;

require dirname(__DIR__) . '/src/bootstrap.php';

function assertSameValue(mixed $expected, mixed $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(sprintf(
            "%s\nExpected: %s\nActual: %s",
            $message,
            var_export($expected, true),
            var_export($actual, true)
        ));
    }
}

function assertTrue(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/** @param class-string<Throwable> $exceptionClass */
function assertThrows(string $exceptionClass, callable $operation, string $message): Throwable
{
    try {
        $operation();
    } catch (Throwable $exception) {
        if ($exception instanceof $exceptionClass) {
            return $exception;
        }
        throw new RuntimeException($message . ': got ' . get_class($exception), 0, $exception);
    }

    throw new RuntimeException($message . ': no exception was thrown.');
}

/** Synthetic fixture builder for tests only; not a real roulette result. */
function fixtureEvent(
    string $id,
    int $number,
    string $color,
    string $type,
    string $startedAt,
    string $settledAt,
    string $tableId = 'configured-table',
    string $status = 'Resolved',
): array {
    return [
        'id' => $id,
        'data' => [
            'startedAt' => $startedAt,
            'settledAt' => $settledAt,
            'status' => $status,
            'gameType' => 'roulette',
            'table' => ['id' => $tableId, 'name' => 'test fixture'],
            'result' => ['outcome' => [
                'number' => $number,
                'color' => $color,
                'type' => $type,
            ]],
        ],
    ];
}

function fixtureRound(
    string $id,
    int $number,
    string $color,
    string $parity,
    string $startedAt,
    string $settledAt,
    string $tableId = 'configured-table',
): Round {
    return (new RoundParser($tableId))->parseJson(json_encode([
        fixtureEvent($id, $number, $color, $parity, $startedAt, $settledAt, $tableId),
    ], JSON_THROW_ON_ERROR))[0];
}

final class QueueTransport implements HttpTransport
{
    /** @var list<HttpResponse|Throwable> */
    public array $queue;
    /** @var list<array{method: string, url: string, headers: array<string, string>, body: ?string}> */
    public array $calls = [];

    /** @param list<HttpResponse|Throwable> $queue */
    public function __construct(array $queue)
    {
        $this->queue = $queue;
    }

    public function send(string $method, string $url, array $headers = [], ?string $body = null): HttpResponse
    {
        $this->calls[] = compact('method', 'url', 'headers', 'body');
        $response = array_shift($this->queue);
        if ($response instanceof Throwable) {
            throw $response;
        }
        if (!$response instanceof HttpResponse) {
            throw new HttpTransportException('No scripted transport response remains.');
        }

        return $response;
    }
}

final class ArrayRoundsSource implements RoundsSource
{
    /** @param list<Round> $rounds */
    public function __construct(private readonly array $rounds)
    {
    }

    public function fetch(): array
    {
        return $this->rounds;
    }
}

final class MemoryRoundRepository implements RoundRepository
{
    /** @var array<string, Round> */
    public array $rows = [];

    public function latestSettledAt(string $tableId): ?DateTimeImmutable
    {
        $timestamps = [];
        foreach ($this->rows as $round) {
            if ($round->tableId === $tableId) {
                $timestamps[] = $round->settledAt;
            }
        }

        if ($timestamps === []) {
            return null;
        }

        usort($timestamps, static fn (DateTimeImmutable $a, DateTimeImmutable $b): int => $b <=> $a);
        return $timestamps[0];
    }

    public function persist(array $rounds, DateTimeImmutable $collectedAt): void
    {
        foreach ($rounds as $round) {
            $this->rows[$round->roundId] ??= $round;
        }
    }
}

$passed = 0;
$test = static function (string $name, callable $operation) use (&$passed): void {
    $operation();
    $passed++;
    echo "PASS {$name}\n";
};

$parser = new RoundParser('configured-table');

$test('column mapper validates European roulette numbers', static function (): void {
    $mapper = new ColumnMapper();
    assertSameValue([1, 2, 3, 1, 2, 3, null], array_map(
        static fn (int $number): ?int => $mapper->map($number),
        [1, 2, 3, 34, 35, 36, 0]
    ), 'Column mapping should follow the European roulette layout.');
    assertThrows(InvalidArgumentException::class, static fn () => $mapper->map(37), 'Out-of-range number must fail.');
});

$test('round monitor separates new observations from durable IDs and reports gaps', static function () use ($parser): void {
    $first = fixtureRound('monitor-1', 1, 'red', 'odd', '2026-01-01T00:00:00Z', '2026-01-01T00:00:01Z');
    $next = fixtureRound('monitor-2', 2, 'black', 'even', '2026-01-01T00:03:00Z', '2026-01-01T00:03:01Z');
    $result = (new RoundMonitor())->classify([$first, $next], ['monitor-1' => true], 90);
    assertSameValue(1, count($result['new_rounds']), 'Previously processed round IDs should not be processed again.');
    assertSameValue(1, $result['duplicates'], 'Monitor should report duplicate observations.');
    assertSameValue([], $result['gap_seconds'], 'A single new round cannot establish an internal gap.');
    $gaps = (new RoundMonitor())->classify([$first, $next], [], 90);
    assertSameValue([180], $gaps['gap_seconds'], 'Monitor should report observed long inter-round intervals.');
});

$test('Telegram sends a bounded descriptive report', static function (): void {
    $transport = new QueueTransport([new HttpResponse(200, '{"ok":true}')]);
    $service = new TelegramService(new RetryingHttpClient($transport, 1, 0), 'test-token', 'test-chat');
    $service->publishReport('Descriptive fixture report; not a prediction.');
    $payload = json_decode((string) $transport->calls[0]['body'], true, 512, JSON_THROW_ON_ERROR);
    assertSameValue('test-chat', $payload['chat_id'], 'Telegram report should target configured chat.');
    assertTrue(str_contains($payload['text'], 'not a prediction'), 'Telegram content should remain descriptive.');
});

$test('Telegram formatter emits escaped HTML, identity, and configurable inline buttons', static function (): void {
    $formatter = new TelegramFormatter('https://example.test/stats', 'https://example.test/method');
    $html = $formatter->patternIdentified('<script>', 'A & B', 40);
    assertTrue(str_contains($html, '<b>🪶 CORVO DA ROLETA | FREE</b>'), 'Professional message should use CORVO identity.');
    assertTrue(str_contains($html, '&lt;script&gt;') && str_contains($html, 'A &amp; B'), 'Dynamic text must be escaped for Telegram HTML.');
    assertSameValue(2, count($formatter->inlineKeyboard()['inline_keyboard'][0]), 'Configured links should appear as inline buttons.');

    $transport = new QueueTransport([new HttpResponse(200, '{"ok":true}')]);
    $service = new TelegramService(new RetryingHttpClient($transport, 1, 0), 'test-token', 'test-chat');
    $service->publishHtml($html, $formatter->inlineKeyboard());
    $payload = json_decode((string) $transport->calls[0]['body'], true, 512, JSON_THROW_ON_ERROR);
    assertSameValue('HTML', $payload['parse_mode'], 'Telegram request must request HTML parsing.');
    assertSameValue(2, count($payload['reply_markup']['inline_keyboard'][0]), 'Telegram request must include inline URL buttons.');
});

$test('Telegram notification gate suppresses duplicates and cooldown bursts', static function (): void {
    $gate = new TelegramNotificationGate();
    assertTrue($gate->shouldPublish('a', 90, 1000), 'First notification should be allowed.');
    assertSameValue(false, $gate->shouldPublish('a', 90, 1200), 'Duplicate notification must be suppressed.');
    assertSameValue(false, $gate->shouldPublish('b', 90, 1050), 'Cooldown should suppress a burst.');
    assertTrue($gate->shouldPublish('b', 90, 1090), 'New content should be allowed after cooldown.');
});

$test('deployment-ready template preserves the approved identity and footer', static function (): void {
    $message = (new TelegramFormatter())->deploymentReady();
    assertTrue(str_contains($message, '👁️ <b>O CORVO ESTÁ DE OLHO!</b>'), 'Startup announcement should use the requested headline.');
    assertTrue(str_contains($message, 'Mesa: Immersive Roulette'), 'Startup announcement should identify the table.');
    assertTrue(str_contains($message, '18+ | Jogue com responsabilidade.'), 'Startup announcement should preserve the supplied footer.');
    $projection = (new TelegramFormatter())->researchProjection([
        'based_on_round_id' => 'fixture-round',
        'interpretation' => 'Pesquisa algorítmica.',
        'strategies' => [
            'fixture_strategy' => [
                'modes' => ['modo_risco' => [2], 'modo_duplo' => [2, 3]],
                'probability_estimates' => [
                    'modo_risco' => [
                        'empirical_oos_hit_rate_ci95' => ['lower' => 0.2, 'upper' => 0.5],
                        'uniform_theoretical_hit_rate' => 12 / 37,
                        'random_baseline_mean_hit_rate' => 0.32,
                    ],
                    'modo_duplo' => [
                        'empirical_oos_hit_rate_ci95' => ['lower' => 0.5, 'upper' => 0.8],
                        'uniform_theoretical_hit_rate' => 24 / 37,
                        'random_baseline_mean_hit_rate' => 0.65,
                    ],
                ],
                'walk_forward_out_of_sample' => [
                    'modo_risco' => ['trials' => 20, 'hit_rate' => 0.35, 'roi' => -0.02],
                    'modo_duplo' => ['trials' => 20, 'hit_rate' => 0.68, 'roi' => -0.03],
                ],
            ],
        ],
    ]);
    assertTrue(str_contains($projection, 'risco 2 (OOS 20 · hit 35,00% [20,00%–50,00%] · ref 32,43% · MC 32,00% · ROI -2,00%)'), 'Projection message should include the single-mode walk-forward metrics, interval and baselines.');
    assertTrue(str_contains($projection, 'duplo 2-3 (OOS 20 · hit 68,00% [50,00%–80,00%] · ref 64,86% · MC 65,00% · ROI -3,00%)'), 'Projection message should include the double-mode walk-forward metrics, interval and baselines.');
});

$test('operational cycle persists through direct, G1, and RED transitions', static function (): void {
    $cycle = new OperationalCycle();
    $base = fixtureRound('cycle-base', 1, 'red', 'odd', '2026-01-01T00:00:00Z', '2026-01-01T00:00:01Z');
    $state = $cycle->advance(OperationalCycle::empty(), $base, [2, 3, 1])['state'];
    assertSameValue([2], $state['pending']['risk_columns'], 'Projection stores the risk selection.');
    assertSameValue([2, 3], $state['pending']['double_columns'], 'Projection stores the double selection.');

    unset($state['pending']['based_on_number']);
    $miss = fixtureRound('cycle-miss', 1, 'red', 'odd', '2026-01-01T00:00:02Z', '2026-01-01T00:00:03Z');
    $transition = $cycle->advance($state, $miss, [1, 2, 3]);
    $state = $transition['state'];
    assertSameValue('awaiting_g1', $state['pending']['stage'], 'First miss must keep the pending cycle open for G1.');
    assertSameValue(1, $state['pending']['based_on_number'], 'Legacy persisted cycle state recovers its trigger number.');
    assertSameValue(false, in_array('projection', array_column($transition['events'], 'type'), true), 'Do not replace an unresolved entry.');

    $g1 = fixtureRound('cycle-g1', 5, 'red', 'odd', '2026-01-01T00:00:04Z', '2026-01-01T00:00:05Z');
    $state = $cycle->advance($state, $g1, null)['state'];
    assertSameValue(1, $state['wins_g1'], 'G1 hit increments the durable cumulative counter.');
    assertSameValue(1, $state['streak'], 'G1 hit increments the win streak.');

    foreach ([8, 9] as $index => $number) {
        $wait = fixtureRound(
            'cycle-g1-cooldown-' . $index,
            $number,
            $number === 8 ? 'black' : 'red',
            $number === 8 ? 'even' : 'odd',
            sprintf('2026-01-01T00:00:%02dZ', 6 + ($index * 2)),
            sprintf('2026-01-01T00:00:%02dZ', 7 + ($index * 2))
        );
        $state = $cycle->advance($state, $wait, null)['state'];
    }
    $directBase = fixtureRound('cycle-direct-base', 1, 'red', 'odd', '2026-01-01T00:00:10Z', '2026-01-01T00:00:11Z');
    $state = $cycle->advance($state, $directBase, [2, 3, 1])['state'];
    $directMiss = fixtureRound('cycle-direct-miss', 1, 'red', 'odd', '2026-01-01T00:00:12Z', '2026-01-01T00:00:13Z');
    $state = $cycle->advance($state, $directMiss, [1, 2, 3])['state'];
    $red = fixtureRound('cycle-red', 4, 'black', 'even', '2026-01-01T00:00:14Z', '2026-01-01T00:00:15Z');
    $transition = $cycle->advance($state, $red, [1, 2, 3]);
    assertSameValue(['red', 'cycle_report', 'projection'], array_column($transition['events'], 'type'), 'RED must trigger the report and next projection.');
    assertSameValue(1, $transition['state']['wins_g1'], 'Accumulated wins survive RED.');
    assertSameValue(1, $transition['state']['losses'], 'RED increments cumulative losses.');
    assertSameValue(0, $transition['state']['streak'], 'RED resets only the current win streak.');
});

$test('double-mode column hit counts as a direct win even when risk column misses', static function (): void {
    $cycle = new OperationalCycle();
    $base = fixtureRound('cycle-double-base', 20, 'black', 'even', '2026-01-01T00:01:00Z', '2026-01-01T00:01:01Z');
    $state = $cycle->advance(OperationalCycle::empty(), $base, [2, 1, 3])['state'];
    $hit = fixtureRound('cycle-double-hit-22', 22, 'black', 'even', '2026-01-01T00:01:02Z', '2026-01-01T00:01:03Z');
    $transition = $cycle->advance($state, $hit, [1, 2, 3]);
    assertSameValue(1, $transition['state']['wins_direct'], 'Number 22 maps to column 1 and is covered by the 2+1 double projection.');
    assertSameValue(0, $transition['state']['wins_g1'], 'A direct double-mode hit must not wait for G1.');
    assertSameValue('direct', $transition['events'][0]['type'], 'The covered outcome is classified as a direct win.');
});

$test('operational cycle suppresses RED across detected source gaps', static function (): void {
    $cycle = new OperationalCycle();
    $base = fixtureRound('gap-base', 7, 'red', 'odd', '2026-01-01T00:00:00Z', '2026-01-01T00:00:01Z');
    $state = $cycle->advance(OperationalCycle::empty(), $base, [2, 3, 1])['state'];
    $afterGap = fixtureRound('gap-next', 4, 'black', 'even', '2026-01-01T00:03:00Z', '2026-01-01T00:03:01Z');
    $transition = $cycle->advance($state, $afterGap, null, true);
    assertSameValue(0, $transition['state']['losses'], 'A missing interval must not be settled as a RED.');
    assertSameValue(null, $transition['state']['pending'], 'The uncertain cycle must be abandoned.');
    assertSameValue(['gap_reset'], array_column($transition['events'], 'type'), 'Gap handling emits only the reset event without a validated selection.');
});

$test('operational cycle waits two observed rounds after a G1 win', static function (): void {
    $cycle = new OperationalCycle();
    $base = fixtureRound('cooldown-base', 20, 'black', 'even', '2026-01-01T00:02:00Z', '2026-01-01T00:02:01Z');
    $state = $cycle->advance(OperationalCycle::empty(), $base, [2, 3, 1])['state'];
    $directMiss = fixtureRound('cooldown-direct-miss', 1, 'red', 'odd', '2026-01-01T00:02:02Z', '2026-01-01T00:02:03Z');
    $state = $cycle->advance($state, $directMiss, [1, 2, 3])['state'];
    $g1Hit = fixtureRound('cooldown-g1-hit', 5, 'red', 'odd', '2026-01-01T00:02:04Z', '2026-01-01T00:02:05Z');
    $transition = $cycle->advance($state, $g1Hit, [2, 1, 3]);
    $state = $transition['state'];
    assertSameValue(['g1'], array_column($transition['events'], 'type'), 'G1 win starts cooldown instead of projecting immediately.');
    assertSameValue(2, $state['cooldown_rounds'], 'Two subsequent observed rounds are held.');

    foreach ([8, 9] as $index => $number) {
        $round = fixtureRound(
            'cooldown-wait-' . $index,
            $number,
            $number === 8 ? 'black' : 'red',
            $number === 8 ? 'even' : 'odd',
            sprintf('2026-01-01T00:02:%02dZ', 6 + ($index * 2)),
            sprintf('2026-01-01T00:02:%02dZ', 7 + ($index * 2))
        );
        $transition = $cycle->advance($state, $round, [2, 1, 3]);
        $state = $transition['state'];
        assertTrue(!in_array('projection', array_column($transition['events'], 'type'), true), 'No entry is projected during either cooldown round.');
    }
    assertSameValue(0, $state['cooldown_rounds'], 'Cooldown ends after two observed rounds.');

    $resume = fixtureRound('cooldown-resume', 10, 'black', 'even', '2026-01-01T00:02:10Z', '2026-01-01T00:02:11Z');
    $transition = $cycle->advance($state, $resume, [2, 1, 3]);
    assertTrue(in_array('projection', array_column($transition['events'], 'type'), true), 'Signal generation resumes on the round after the two-round pause.');
});

$test('automatic strategy selection remains off until OOS validation is sufficient', static function () use ($parser): void {
    $rounds = $parser->parseRecords([
        fixtureEvent('selector-1', 1, 'red', 'odd', '2026-01-01T00:00:00Z', '2026-01-01T00:00:01Z'),
        fixtureEvent('selector-2', 2, 'black', 'even', '2026-01-01T00:00:02Z', '2026-01-01T00:00:03Z'),
    ]);
    assertSameValue(null, (new StrategyLab())->validatedNextSelection($rounds), 'Short histories cannot authorize automatic entries.');
});

$test('automatic selector validates OOS signals from 200 held-out trials', static function (): void {
    $rounds = [];
    $origin = new DateTimeImmutable('2026-01-01T00:00:00Z');
    for ($index = 0; $index < 410; $index++) {
        $settledAt = $origin->modify('+' . ($index * 60) . ' seconds');
        $rounds[] = new Round(
            'selector-validation-' . $index,
            'configured-table',
            1,
            1,
            'red',
            'odd',
            $settledAt->modify('-50 seconds'),
            $settledAt
        );
    }
    $selection = (new StrategyLab())->validatedNextSelection($rounds);
    assertTrue(is_array($selection), 'A deliberately strong synthetic OOS signal should pass the statistical gate.');
    assertTrue($selection['oos_rounds'] >= 200, 'Qualified selection must include the minimum OOS sample.');
    assertTrue($selection['adjusted_lower_bounds']['modo_risco'] > 1 / 3, 'Risk mode lower bound must clear its break-even rate.');
    assertTrue($selection['adjusted_lower_bounds']['modo_duplo'] > 2 / 3, 'Double mode lower bound must clear its break-even rate.');
    assertSameValue(1.0, $selection['signal_rate'], 'Among validated strategies, prefer the one with the highest recent signal coverage.');
});

$test('operational Telegram templates use the requested CORVO messages', static function (): void {
    $formatter = new TelegramFormatter();
    $projection = $formatter->corvoProjection(17, [2], [2, 3]);
    assertTrue(str_contains($projection, '🔎 <b>PROJEÇÃO DO CORVO</b>'), 'Projection uses the requested title.');
    assertTrue(str_contains($projection, 'Modo Duplo: <b>2 + 3</b>'), 'Projection prints both double columns.');
    assertTrue(str_contains($projection, 'Modo Risco: <b>2</b>'), 'Projection prints the risk column.');
    assertTrue(str_contains($projection, 'Entrada após: <b>17</b>'), 'Projection shows the trigger number instead of its round ID.');
    assertTrue(str_contains($formatter->corvoDirectWin(5, 2, 4), 'WIN DIRETO'), 'Direct-win template is available.');
    assertTrue(str_contains($formatter->corvoG1Win(5, 2, 4), 'WIN G1'), 'G1 template is available.');
    assertTrue(str_contains($formatter->corvoG1Win(5, 2, 4), 'Aguardar 2 rodadas'), 'G1 win template explains the two-round cooldown.');
    assertTrue(str_contains($formatter->corvoAnalyzing(31), 'O CORVO ESTÁ ANALISANDO'), 'Analysis-wait message keeps the CORVO identity.');
    assertTrue(str_contains($formatter->corvoAnalyzing(31), 'Nenhuma estratégia passou os critérios estatísticos'), 'Analysis-wait message explains why no projection was sent.');
    assertTrue(str_contains($formatter->corvoAnalyzing(31), 'ÚLTIMO NÚMERO: <b>31</b>'), 'Analysis-wait message includes the latest observed number.');
    assertTrue(str_contains($formatter->corvoRed(), 'Encerrando ciclo'), 'RED template is available.');
    assertTrue(str_contains($formatter->corvoCycleReport(['wins_direct' => 2, 'wins_g1' => 1, 'losses' => 1]), 'Assertividade: 75,00%'), 'Cycle report computes cumulative accuracy.');
    assertTrue(str_contains($formatter->apiUnavailable('roleta', 'stale_source_snapshot'), 'atualizar a fonte: roleta'), 'Source outage copy uses a direct, grammatical source label.');
    assertTrue(!method_exists($formatter, 'observedResult'), 'Generic observed-result Telegram message is removed.');
});

$test('operational cycle snapshots use the existing append-only Supabase table', static function (): void {
    $transport = new QueueTransport([
        new HttpResponse(200, '[]'),
        new HttpResponse(201, ''),
    ]);
    $repository = new SupabaseCycleStateRepository(
        new RetryingHttpClient($transport, 1, 0),
        'https://project.supabase.co',
        'sb_secret_test_key',
        'configured-table'
    );
    assertSameValue(null, $repository->latest(), 'No cycle state should produce a null bootstrap state.');
    $round = fixtureRound('cycle-persisted-round', 8, 'black', 'even', '2026-01-01T00:00:00Z', '2026-01-01T00:00:01Z');
    $state = (new OperationalCycle())->advance(OperationalCycle::empty(), $round, [2, 3, 1])['state'];
    $repository->append($round->roundId, $state, $round->settledAt);
    assertTrue(str_contains($transport->calls[0]['url'], 'corvo_operational_cycle'), 'Latest-state query must filter the cycle snapshots.');
    $payload = json_decode((string) $transport->calls[1]['body'], true, 32, JSON_THROW_ON_ERROR);
    assertSameValue(1, count($payload), 'Cycle snapshot is inserted as one flat PostgREST row.');
    assertSameValue($round->roundId, $payload[0]['metrics']['round_id'], 'Snapshot records the consolidated source round.');
    assertSameValue([2], $payload[0]['metrics']['state']['pending']['risk_columns'], 'Snapshot persists pending selections.');
});

$test('frequency projection ranks only the configured fifty-round analysis window', static function (): void {
    $rounds = [];
    $columns = array_merge(array_fill(0, 40, 1), array_fill(0, 25, 2));
    foreach ($columns as $index => $column) {
        $number = $column;
        $timestamp = (new DateTimeImmutable('2026-01-01T00:00:00Z'))
            ->modify('+' . ($index + 1) . ' seconds')
            ->format(DATE_ATOM);
        $rounds[] = fixtureRound(
            'frequency-window-' . $index,
            $number,
            $column === 2 ? 'black' : 'red',
            $column === 2 ? 'even' : 'odd',
            $timestamp,
            $timestamp
        );
    }
    $selections = (new StrategyLab(analysisWindowSize: 50))->nextSelections($rounds);
    assertSameValue([2, 1, 3], $selections['frequencia_janela']['ranked_columns'], 'Older column-1 rounds must fall outside the last-50 frequency window.');
});

$test('pattern analysis reports descriptive counts, transitions and streaks', static function () use ($parser): void {
    $rounds = $parser->parseRecords([
        fixtureEvent('pattern-1', 1, 'red', 'odd', '2026-01-01T00:00:00Z', '2026-01-01T00:00:01Z'),
        fixtureEvent('pattern-2', 4, 'black', 'even', '2026-01-01T00:00:02Z', '2026-01-01T00:00:03Z'),
        fixtureEvent('pattern-0', 0, 'green', 'zero', '2026-01-01T00:00:04Z', '2026-01-01T00:00:05Z'),
        fixtureEvent('pattern-3', 3, 'red', 'odd', '2026-01-01T00:00:06Z', '2026-01-01T00:00:07Z'),
    ]);
    $stats = (new PatternAnalyzer())->analyze($rounds);
    assertSameValue([1 => 2, 2 => 0, 3 => 1], $stats['column_counts'], 'Counts should exclude zero from columns.');
    assertSameValue(1, $stats['zero_count'], 'Zero outcomes should be reported separately.');
    assertSameValue(
        ['C1' => ['count' => 2, 'frequency' => 0.5], 'C2' => ['count' => 0, 'frequency' => 0.0],
            'C3' => ['count' => 1, 'frequency' => 0.25], 'zero' => ['count' => 1, 'frequency' => 0.25]],
        $stats['column_distribution'],
        'Dashboard distribution exposes C1, C2, C3, and zero over the analysis window.'
    );
    assertSameValue(0, $stats['alternations'], 'A zero interrupts column alternation.');
    assertSameValue(1, $stats['transitions']['zero']['3'], 'Zero-to-column transitions should be represented.');
    assertSameValue(4, $stats['maximum_absence_in_sample'][2], 'Never-observed columns should have an absence equal to the window length.');
    assertTrue(str_contains($stats['interpretation'], 'not future probabilities'), 'Output must not imply prediction.');
});

$test('risk and validation metrics include losses, drawdown and uncertainty', static function (): void {
    $risk = (new RiskEngine())->summarize([2, -1, -1, 2]);
    assertSameValue(2, $risk['net_units'], 'Virtual net outcome must include losses.');
    assertSameValue(2, $risk['max_drawdown_units'], 'Maximum peak-to-trough drawdown should be tracked.');
    assertSameValue(2, $risk['losses'], 'Loss count should be tracked.');
    $validation = new ValidationEngine();
    assertSameValue([1, 2, 3], $validation->chronologicalSplit([1, 2, 3, 4, 5], 0.6)['training'], 'Split must preserve chronology.');
    assertTrue($validation->proportionInterval(5, 10)['lower'] < 0.5, 'Wilson interval should express uncertainty.');
    assertSameValue(null, $validation->proportionInterval(0, 0), 'Empty sample has no interval.');
    assertSameValue(0.5 - (12 / 37), $validation->compareColumnHitRate(5, 10)['observed_minus_baseline'], 'Validation should compare held-out hit rate to chance baseline.');
});

$test('backtesting uses only prior history and simulation records every virtual round', static function () use ($parser): void {
    $events = [];
    for ($i = 0; $i < 35; $i++) {
        $number = ($i % 3) + 1;
        $events[] = fixtureEvent(
            'backtest-' . $i,
            $number,
            $number === 2 ? 'black' : 'red',
            $number === 2 ? 'even' : 'odd',
            sprintf('2026-01-01T00:%02d:00Z', $i),
            sprintf('2026-01-01T00:%02d:01Z', $i)
        );
    }
    $rounds = $parser->parseRecords($events);
    $trainingSizes = [];
    $backtest = (new BacktestingEngine())->run($rounds, static function (array $history) use (&$trainingSizes): int {
        $trainingSizes[] = count($history);
        return $history[0]->columnNo;
    }, 30);
    assertSameValue(5, $backtest['trials'], 'Only the held-out chronological tail should be evaluated.');
    assertSameValue('walk_forward_expanding_window', $backtest['mode'], 'Backtest should explicitly report its temporal validation scheme.');
    assertSameValue(30, $backtest['initial_training_rounds'], 'Initial chronological training window should be separated.');
    assertSameValue(5, $backtest['validation_rounds'], 'Only later observations should be in the validation tail.');
    assertSameValue(5, count($backtest['records']), 'Backtest should preserve per-round audit records.');
    assertSameValue([30, 31, 32, 33, 34], $trainingSizes, 'Each decision must see only the strictly prior chronological history.');
    $simulation = (new SimulationEngine())->run($rounds, static fn (array $history): ?int => 1, 30);
    assertSameValue(35, count($simulation['records']), 'Simulation should record training/no-trial rounds too.');
    assertSameValue(5, $simulation['validation_rounds'], 'Simulation should report out-of-sample period size.');
    assertSameValue('virtual_only', $simulation['mode'], 'Simulation must be explicitly virtual.');
    assertTrue(in_array(-1, array_column($simulation['records'], 'net_units'), true), 'Simulation must retain losing trials.');
    assertSameValue(1, (new PerformanceTracker())->summarize([$simulation])['run_count'], 'Virtual simulation history should be auditable.');
    assertSameValue(0, (new PerformanceTracker())->summarize([[
        'simulation_id' => hash('sha256', 'delivery-event'),
        'table_id' => 'test-table',
        'created_at' => '2026-01-01T00:00:00Z',
        'mode' => 'virtual_only',
        'metrics' => ['evaluation_type' => 'delivery_claim'],
    ]])['run_count'], 'Persistent dedupe ledger rows must not pollute performance reports.');
    assertSameValue(35, (new ColumnEngine())->analyze($rounds, 35)['sample_size'], 'Column engine should analyze configured window.');
});

$test('StrategyLab evaluates each hypothesis/mode independently with direct, G1, and random baselines', static function () use ($parser): void {
    $events = [];
    for ($i = 0; $i < 45; $i++) {
        $number = match ($i % 5) {
            0 => 0,
            1, 2 => 1,
            3 => 13,
            default => 2,
        };
        $events[] = fixtureEvent(
            'lab-' . $i,
            $number,
            $number === 0 ? 'green' : (in_array($number, [1, 3, 5, 7, 9, 12, 14, 16, 18, 19, 21, 23, 25, 27, 30, 32, 34, 36], true) ? 'red' : 'black'),
            $number === 0 ? 'zero' : (($number % 2) === 0 ? 'even' : 'odd'),
            sprintf('2026-01-01T00:%02d:00Z', $i),
            sprintf('2026-01-01T00:%02d:01Z', $i)
        );
    }
    $rounds = $parser->parseRecords($events);
    $lab = new StrategyLab();
    $results = $lab->evaluate($rounds, 30, 25, 7);
    assertSameValue(20, count($results), 'Ten hypotheses should each receive separate risk and double evaluations.');
    assertSameValue(10, count(array_unique(array_column($results, 'strategy_id'))), 'Hypothesis metrics must not be pooled.');
    foreach ($results as $result) {
        assertSameValue('virtual_only', $result['mode'], 'Every evaluation must be clearly virtual.');
        assertSameValue(15, $result['out_of_sample_rounds'], 'Only the chronological tail after training belongs to OOS.');
        assertSameValue(25, $result['random_baseline']['runs'], 'Each evaluation should compare against randomized column choices.');
        assertTrue(array_key_exists('losses', $result['direct']), 'Direct outcome must include all losses.');
        assertTrue(array_key_exists('full_losses', $result['g1']), 'G1 metrics must separately track complete losses.');
        assertTrue(array_key_exists('roi_ci95_approx', $result['g1']), 'G1 returns should include an uncertainty interval.');
        assertTrue(str_contains($result['theoretical_comparison']['note'], 'não é previsão'), 'Theoretical comparison must not imply prediction.');
    }
    $research = (new ResearchEvaluationEngine())->evaluate($rounds, 30, 5, 7);
    assertSameValue('virtual_only', $research['mode'], 'Combined engine must identify private virtual research.');
    assertSameValue(45, $research['historical_analysis']['sample_size'], 'Combined engine must include descriptive ColumnEngine analysis.');
    assertSameValue('research_projection', $research['next_round_projection']['mode'], 'Research engine must label its projection.');
    assertSameValue(10, count($research['next_round_projection']['strategies']), 'Each registered hypothesis must receive an independently computed projection.');
    foreach ($research['next_round_projection']['strategies'] as $projection) {
        assertSameValue(2, count($projection['probability_estimates']), 'Research projections must expose separately typed mode estimates.');
        if ($projection['ranked_columns'] !== null) {
            assertSameValue(1, count($projection['modes']['modo_risco']), 'Single-column projection must select one column.');
            assertSameValue(2, count($projection['modes']['modo_duplo']), 'Double-column projection must select two columns.');
        } else {
            assertSameValue(null, $projection['modes']['modo_risco'], 'Untriggered rules must not emit a single-column projection.');
            assertSameValue(null, $projection['modes']['modo_duplo'], 'Untriggered rules must not emit a double-column projection.');
        }
    }
});

$test('valid payload parsing, table/status filtering, chronological order', static function () use ($parser): void {
    $pending = fixtureEvent('fixture-pending', 19, 'Red', 'Odd', '2026-01-01T00:00:00Z', '2026-01-01T00:00:50Z', 'configured-table', 'Spinning');
    unset($pending['data']['result']);
    $body = json_encode([
        fixtureEvent('fixture-new', 2, 'Black', 'Even', '2026-01-01T00:01:00Z', '2026-01-01T00:01:50Z'),
        fixtureEvent('fixture-other', 19, 'Red', 'Odd', '2026-01-01T00:00:00Z', '2026-01-01T00:00:50Z', 'other-table'),
        $pending,
        fixtureEvent('fixture-old', 19, 'Red', 'Odd', '2026-01-01T00:00:00Z', '2026-01-01T00:00:50Z'),
    ], JSON_THROW_ON_ERROR);

    $rounds = $parser->parseJson($body);
    assertSameValue(['fixture-old', 'fixture-new'], array_map(
        static fn (Round $round): string => $round->roundId,
        $rounds
    ), 'Parsed rounds should be filtered and sorted oldest-first.');
});

$test('invalid number is rejected', static function () use ($parser): void {
    assertThrows(InvalidRoundDataException::class, static fn () => $parser->parseRecords([
        fixtureEvent('fixture-invalid-number', 37, 'Red', 'Odd', '2026-01-01T00:00:00Z', '2026-01-01T00:00:50Z'),
    ]), 'Number 37 must fail validation');
});

$test('color and parity are checked against the roulette number', static function () use ($parser): void {
    assertThrows(InvalidRoundDataException::class, static fn () => $parser->parseRecords([
        fixtureEvent('fixture-invalid-color', 19, 'Black', 'Odd', '2026-01-01T00:00:00Z', '2026-01-01T00:00:50Z'),
    ]), 'A mismatched color must fail');

    assertThrows(InvalidRoundDataException::class, static fn () => $parser->parseRecords([
        fixtureEvent('fixture-invalid-parity', 19, 'Red', 'Even', '2026-01-01T00:00:00Z', '2026-01-01T00:00:50Z'),
    ]), 'A mismatched parity must fail');
});

$test('zero is green and has zero parity', static function () use ($parser): void {
    $rounds = $parser->parseRecords([
        fixtureEvent('fixture-zero', 0, 'Green', 'Zero', '2026-01-01T00:00:00Z', '2026-01-01T00:00:50Z'),
    ]);
    assertSameValue('green', $rounds[0]->color, 'Zero color should normalize to green.');
    assertSameValue('zero', $rounds[0]->parity, 'Zero should not be classified as even.');
});

$test('resolved winning number derives omitted color and parity', static function () use ($parser): void {
    $event = fixtureEvent('fixture-derived-outcome', 8, 'Black', 'Even', '2026-01-01T00:00:00Z', '2026-01-01T00:00:50Z');
    unset($event['data']['result']['outcome']['color'], $event['data']['result']['outcome']['type']);

    $rounds = $parser->parseRecords([$event]);

    assertSameValue(1, count($rounds), 'A resolved event with a valid winning number should be retained.');
    assertSameValue(2, $rounds[0]->columnNo, 'Number 8 belongs to the second roulette column.');
    assertSameValue('black', $rounds[0]->color, 'Color should be deterministically derived from the number.');
    assertSameValue('even', $rounds[0]->parity, 'Parity should be deterministically derived from the number.');
});

$test('zero derives green and zero labels when source labels are omitted', static function () use ($parser): void {
    $event = fixtureEvent('fixture-zero-derived', 0, 'Green', 'Zero', '2026-01-01T00:00:00Z', '2026-01-01T00:00:50Z');
    unset($event['data']['result']['outcome']['color'], $event['data']['result']['outcome']['type']);

    $rounds = $parser->parseRecords([$event]);

    assertSameValue('green', $rounds[0]->color, 'Zero should derive as green.');
    assertSameValue('zero', $rounds[0]->parity, 'Zero should derive as zero parity.');
    assertSameValue(null, $rounds[0]->columnNo, 'Zero does not belong to a roulette column.');
});

$test('roulette column is mapped from the winning number', static function () use ($parser): void {
    $events = [
        fixtureEvent('fixture-column-one', 1, 'red', 'odd', '2026-01-01T00:00:00Z', '2026-01-01T00:00:50Z'),
        fixtureEvent('fixture-column-two', 2, 'black', 'even', '2026-01-01T00:01:00Z', '2026-01-01T00:01:50Z'),
        fixtureEvent('fixture-column-three', 3, 'red', 'odd', '2026-01-01T00:02:00Z', '2026-01-01T00:02:50Z'),
        fixtureEvent('fixture-column-one-high', 34, 'red', 'even', '2026-01-01T00:03:00Z', '2026-01-01T00:03:50Z'),
        fixtureEvent('fixture-column-two-high', 35, 'black', 'odd', '2026-01-01T00:04:00Z', '2026-01-01T00:04:50Z'),
        fixtureEvent('fixture-column-three-high', 36, 'red', 'even', '2026-01-01T00:05:00Z', '2026-01-01T00:05:50Z'),
    ];

    $rounds = $parser->parseRecords($events);
    assertSameValue([1, 2, 3, 1, 2, 3], array_map(
        static fn (Round $round): ?int => $round->columnNo,
        $rounds
    ), 'European roulette columns should follow the table layout.');
});

$test('source None parity label maps to zero only for the zero outcome', static function () use ($parser): void {
    $zero = $parser->parseRecords([
        fixtureEvent('fixture-zero-none-label', 0, 'Green', 'None', '2026-01-01T00:00:00Z', '2026-01-01T00:00:50Z'),
    ]);
    assertSameValue('zero', $zero[0]->parity, 'The source None label should normalize to zero parity for number zero.');

    assertThrows(InvalidRoundDataException::class, static fn () => $parser->parseRecords([
        fixtureEvent('fixture-nonzero-none-label', 8, 'Black', 'None', '2026-01-01T00:00:00Z', '2026-01-01T00:00:50Z'),
    ]), 'The source None label must not be accepted for a nonzero outcome.');
});

$test('duplicate IDs in one API response are collapsed', static function () use ($parser): void {
    $event = fixtureEvent('fixture-duplicate', 19, 'Red', 'Odd', '2026-01-01T00:00:00Z', '2026-01-01T00:00:50Z');
    assertSameValue(1, count($parser->parseRecords([$event, $event])), 'Duplicate round IDs should be unique.');
});

$test('invalid JSON is rejected without parsing or persistence', static function (): void {
    $transport = new QueueTransport([new HttpResponse(200, '{invalid')]);
    $client = new EvolutionRoundsClient(
        new RetryingHttpClient($transport, 1, 0),
        'https://source.example/rounds',
        new RoundParser('configured-table')
    );
    assertThrows(InvalidRoundDataException::class, static fn () => $client->fetch(), 'Malformed JSON must fail');
});

$test('API unavailable triggers bounded exponential backoff and no synthetic rounds', static function (): void {
    $transport = new QueueTransport([
        new HttpResponse(503, ''),
        new HttpResponse(503, ''),
        new HttpResponse(503, ''),
    ]);
    $delays = [];
    $client = new RetryingHttpClient(
        $transport,
        3,
        500,
        static function (int $milliseconds) use (&$delays): void {
            $delays[] = $milliseconds;
        }
    );
    $source = new EvolutionRoundsClient(
        $client,
        'https://source.example/rounds',
        new RoundParser('configured-table')
    );
    $repository = new MemoryRoundRepository();
    $collector = new RoundCollector($source, $repository, 'configured-table');

    $error = assertThrows(HttpException::class, static fn () => $collector->collectOnce(), '503 should fail after retries');
    assertSameValue(503, $error->statusCode, 'Final HTTP status should remain available for diagnostics.');
    assertSameValue([500, 1000], $delays, 'Retries should use exponential backoff.');
    assertSameValue(3, count($transport->calls), 'Retry attempts should be bounded.');
    assertSameValue([], $repository->rows, 'An unavailable source must not write simulated or empty rows.');
});

$test('transport timeout is retried and then returns only the real response', static function (): void {
    $transport = new QueueTransport([
        new HttpTransportException('test timeout'),
        new HttpResponse(200, '[]'),
    ]);
    $delays = [];
    $client = new RetryingHttpClient(
        $transport,
        2,
        250,
        static function (int $milliseconds) use (&$delays): void {
            $delays[] = $milliseconds;
        }
    );

    assertSameValue(200, $client->request('GET', 'https://source.example')->statusCode, 'Retry should return successful HTTP response.');
    assertSameValue([250], $delays, 'A transport failure should use the configured backoff.');
});

$test('default retry sleeper accepts PHP usleep void return', static function (): void {
    $transport = new QueueTransport([
        new HttpTransportException('test timeout'),
        new HttpResponse(200, '[]'),
    ]);
    $client = new RetryingHttpClient($transport, 2, 0);

    assertSameValue(
        200,
        $client->request('GET', 'https://source.example')->statusCode,
        'Default backoff must retry without a return-type error.'
    );
});

$test('source response from another table is not accepted', static function () use ($parser): void {
    $rounds = $parser->parseRecords([
        fixtureEvent('fixture-other-table', 19, 'Red', 'Odd', '2026-01-01T00:00:00Z', '2026-01-01T00:00:50Z', 'other-table'),
    ]);
    assertSameValue([], $rounds, 'Only the configured table should be collected.');
});

$test('stale source data is reported', static function (): void {
    $round = fixtureRound(
        'fixture-stale',
        19,
        'red',
        'odd',
        '2020-01-01T00:00:00Z',
        '2020-01-01T00:00:50Z'
    );
    $fixedNow = new DateTimeImmutable('2026-01-01T00:00:00Z');
    $collector = new RoundCollector(
        new ArrayRoundsSource([$round]),
        new MemoryRoundRepository(),
        $round->tableId,
        180,
        90,
        static fn (): DateTimeImmutable => $fixedNow
    );
    assertSameValue(true, $collector->collectOnce()->stale, 'Old source timestamps should be flagged stale.');
});

$test('possible gaps are detected by timestamp threshold', static function (): void {
    $first = fixtureRound('fixture-gap-a', 19, 'red', 'odd', '2026-01-01T00:00:00Z', '2026-01-01T00:00:50Z');
    $second = fixtureRound('fixture-gap-b', 2, 'black', 'even', '2026-01-01T00:03:00Z', '2026-01-01T00:03:50Z');
    $collector = new RoundCollector(
        new ArrayRoundsSource([$first, $second]),
        new MemoryRoundRepository(),
        $first->tableId,
        180,
        90,
        static fn (): DateTimeImmutable => new DateTimeImmutable('2026-01-01T00:04:00Z')
    );
    assertSameValue([180], $collector->collectOnce()->gapSeconds, 'A gap above threshold should be reported.');
});

$test('repository survives collector reconstruction and prevents duplicates', static function (): void {
    $repository = new MemoryRoundRepository();
    $first = fixtureRound('fixture-persist-a', 19, 'red', 'odd', '2026-01-01T00:00:00Z', '2026-01-01T00:00:50Z');
    $second = fixtureRound('fixture-persist-b', 2, 'black', 'even', '2026-01-01T00:01:00Z', '2026-01-01T00:01:50Z');
    $clock = static fn (): DateTimeImmutable => new DateTimeImmutable('2026-01-01T00:02:00Z');

    $firstReport = (new RoundCollector(new ArrayRoundsSource([$first]), $repository, $first->tableId, 180, 90, $clock))->collectOnce();
    $secondReport = (new RoundCollector(new ArrayRoundsSource([$first, $second]), $repository, $first->tableId, 180, 90, $clock))->collectOnce();
    $thirdReport = (new RoundCollector(new ArrayRoundsSource([$first, $second]), $repository, $first->tableId, 180, 90, $clock))->collectOnce();

    assertSameValue(2, count($repository->rows), 'Reconstructed collectors should rely on repository IDs for recovery.');
    assertSameValue($second->settledAt, $repository->latestSettledAt($first->tableId), 'Checkpoint should be the latest settled round.');
    assertSameValue(['fixture-persist-a'], array_map(static fn (Round $round): string => $round->roundId, $firstReport->newRounds), 'First seen result should be new once.');
    assertSameValue(['fixture-persist-b'], array_map(static fn (Round $round): string => $round->roundId, $secondReport->newRounds), 'Only the newer result should be processed next.');
    assertSameValue([], $thirdReport->newRounds, 'Repeated source results should not be processed again.');
    assertSameValue(2, $thirdReport->duplicateCount, 'Already checkpointed observations should be counted.');
});

$test('Supabase repository sends only sanitized rows and requests duplicate-ignore upsert', static function (): void {
    $transport = new QueueTransport([
        new HttpResponse(200, '[]'),
        new HttpResponse(201, ''),
    ]);
    $httpClient = new RetryingHttpClient($transport, 1, 0);
    $repository = new SupabaseRoundRepository(
        $httpClient,
        'https://project.supabase.co',
        'test-service-role-key'
    );
    assertSameValue(null, $repository->latestSettledAt('configured-table'), 'Empty database should have no checkpoint.');
    assertSameValue(
        'Bearer test-service-role-key',
        $transport->calls[0]['headers']['Authorization'],
        'Legacy service_role JWTs should remain supported as Bearer tokens.'
    );

    $round = fixtureRound('fixture-supabase', 0, 'green', 'zero', '2026-01-01T00:00:00Z', '2026-01-01T00:00:50Z');
    $repository->persist([$round], new DateTimeImmutable('2026-01-01T00:01:00Z'));
    $insertCall = $transport->calls[1];
    assertTrue(str_contains($insertCall['url'], 'on_conflict=round_id'), 'Persistence should conflict on round ID.');
    assertSameValue(
        'resolution=ignore-duplicates,return=minimal',
        $insertCall['headers']['Prefer'],
        'Duplicate rows should be ignored by the database.'
    );
    $storedFields = json_decode((string) $insertCall['body'], true, 512, JSON_THROW_ON_ERROR);
    assertSameValue(
        ['round_id', 'table_id', 'number', 'color', 'parity', 'started_at', 'settled_at', 'collected_at'],
        array_keys($storedFields[0]),
        'Only insertable round fields should be sent to Supabase.'
    );
    assertSameValue(null, $round->columnNo, 'A zero result should have no roulette column.');
    assertTrue(!str_contains((string) $insertCall['body'], 'winner'), 'Player/winner information must never be persisted.');
    assertTrue(str_ends_with($storedFields[0]['settled_at'], 'Z'), 'Timestamps must be serialized in UTC.');
});

$test('Supabase secret API keys are sent as apikey and not as Bearer JWTs', static function (): void {
    $transport = new QueueTransport([
        new HttpResponse(200, '[]'),
    ]);
    $repository = new SupabaseRoundRepository(
        new RetryingHttpClient($transport, 1, 0),
        'https://project.supabase.co',
        'sb_secret_synthetic_test_key'
    );

    $repository->latestSettledAt('configured-table');
    $headers = $transport->calls[0]['headers'];
    assertSameValue('sb_secret_synthetic_test_key', $headers['apikey'], 'The secret API key belongs in the apikey header.');
    assertTrue(!isset($headers['Authorization']), 'An opaque sb_secret key must not be sent as a JWT Bearer token.');
});

$test('Supabase checkpoint timestamps are normalized to UTC', static function (): void {
    $transport = new QueueTransport([
        new HttpResponse(200, '[{"settled_at":"2026-01-01T05:00:00-05:00"}]'),
    ]);
    $repository = new SupabaseRoundRepository(
        new RetryingHttpClient($transport, 1, 0),
        'https://project.supabase.co',
        'test-service-role-key'
    );
    $checkpoint = $repository->latestSettledAt('configured-table');
    assertSameValue('2026-01-01T10:00:00+00:00', $checkpoint?->format('Y-m-d\TH:i:sP'), 'Database checkpoint should normalize to UTC.');
});

$test('Supabase historical rounds are mapped and returned chronologically', static function (): void {
    $transport = new QueueTransport([
        new HttpResponse(200, json_encode([
            [
                'round_id' => 'history-2', 'table_id' => 'configured-table', 'number' => 35,
                'color' => 'black', 'parity' => 'odd', 'started_at' => '2026-01-01T00:01:00Z',
                'settled_at' => '2026-01-01T00:01:10Z',
            ],
            [
                'round_id' => 'history-1', 'table_id' => 'configured-table', 'number' => 0,
                'color' => 'green', 'parity' => 'zero', 'started_at' => '2026-01-01T00:00:00Z',
                'settled_at' => '2026-01-01T00:00:10Z',
            ],
        ], JSON_THROW_ON_ERROR)),
    ]);
    $repository = new SupabaseRoundRepository(
        new RetryingHttpClient($transport, 1, 0),
        'https://project.supabase.co',
        'sb_secret_test_key'
    );
    $history = $repository->latestRounds('configured-table', 100);
    assertSameValue(['history-1', 'history-2'], array_map(static fn (Round $round): string => $round->roundId, $history), 'Historical results must be chronological.');
    assertSameValue([null, 2], array_map(static fn (Round $round): ?int => $round->columnNo, $history), 'Database history should derive columns, including zero.');
    assertTrue(str_contains($transport->calls[0]['url'], 'limit=100'), 'History query should use configured bounds.');
});

$test('Supabase simulation repository stores complete virtual runs and reads summaries', static function (): void {
    $transport = new QueueTransport([
        new HttpResponse(201, ''),
        new HttpResponse(200, '[{"simulation_id":"sim-test","created_at":"2026-01-01T00:00:00Z","mode":"virtual_only","metrics":{"losses":1}}]'),
    ]);
    $repository = new SupabaseSimulationRepository(
        new RetryingHttpClient($transport, 1, 0),
        'https://project.supabase.co',
        'sb_secret_test_key'
    );
    $repository->append([
        'simulation_id' => 'sim-test',
        'table_id' => 'test-table',
        'created_at' => '2026-01-01T00:00:00Z',
        'mode' => 'virtual_only',
        'records' => [['round_id' => 'fixture-only', 'net_units' => -1]],
        'metrics' => ['losses' => 1],
    ]);
    $rows = $repository->latest();
    $body = json_decode((string) $transport->calls[0]['body'], true, 512, JSON_THROW_ON_ERROR);
    assertSameValue('virtual_only', $body[0]['mode'], 'Persisted run must be virtual-only.');
    assertSameValue(-1, $body[0]['records'][0]['net_units'], 'Audit trail must retain losses.');
    assertSameValue('sim-test', $rows[0]['simulation_id'], 'Performance summaries should be queryable.');
    assertTrue(!isset($transport->calls[0]['headers']['Authorization']), 'Opaque secret keys must not be sent as Bearer tokens.');
});

$test('Supabase delivery ledger claims once and keeps the event key durable', static function (): void {
    $transport = new QueueTransport([
        new HttpResponse(201, json_encode([
            ['simulation_id' => hash('sha256', 'deployment-ready:abcdef0')],
        ], JSON_THROW_ON_ERROR)),
        new HttpResponse(201, '[]'),
        new HttpResponse(201, json_encode([
            ['simulation_id' => hash('sha256', 'cycle:analysis-wait:round-42')],
        ], JSON_THROW_ON_ERROR)),
    ]);
    $ledger = new SupabaseDeliveryLedger(
        new RetryingHttpClient($transport, 1, 0),
        'https://project.supabase.co',
        'sb_secret_test_key',
        'configured-table'
    );
    assertSameValue(true, $ledger->claim('deployment-ready:abcdef0', 'deployment_ready', ['deployment_id' => 'abcdef0']), 'First insert should acquire the announcement claim.');
    assertSameValue(false, $ledger->claim('deployment-ready:abcdef0', 'deployment_ready', ['deployment_id' => 'abcdef0']), 'Conflict-ignore response should suppress restart duplicates.');
    assertSameValue(true, $ledger->claim('cycle:analysis-wait:round-42', 'analysis_wait'), 'Per-round analysis status can be deduplicated durably.');
    assertTrue(str_contains($transport->calls[0]['url'], '/rest/v1/simulation_runs?'), 'Durable claim must use the existing Supabase audit table.');
    assertTrue(str_contains($transport->calls[0]['headers']['Prefer'], 'resolution=ignore-duplicates'), 'Claim insertion must be idempotent.');
    $insertPayload = json_decode((string) $transport->calls[0]['body'], true, 32, JSON_THROW_ON_ERROR);
    assertSameValue(1, count($insertPayload), 'PostgREST insert body must be a one-row array, not nested.');
    assertSameValue(hash('sha256', 'deployment-ready:abcdef0'), $insertPayload[0]['simulation_id'], 'Insert must submit the expected simulation ID.');
    assertTrue(!isset($transport->calls[0]['headers']['Authorization']), 'Opaque Supabase secrets must not be sent as Bearer tokens.');
});

$test('ColumnResearchService loads Supabase history and persists separate strategy/mode runs', static function (): void {
    $rows = [];
    for ($index = 0; $index < 36; $index++) {
        $number = $index % 4 === 0 ? 0 : (($index % 3) + 1);
        $column = $number === 0 ? null : ((($number - 1) % 3) + 1);
        $isRed = in_array($number, [1, 3, 5, 7, 9, 12, 14, 16, 18, 19, 21, 23, 25, 27, 30, 32, 34, 36], true);
        $rows[] = [
            'round_id' => 'service-' . $index,
            'table_id' => 'configured-table',
            'number' => $number,
            'color' => $number === 0 ? 'green' : ($isRed ? 'red' : 'black'),
            'parity' => $number === 0 ? 'zero' : (($number % 2) === 0 ? 'even' : 'odd'),
            'started_at' => sprintf('2026-01-01T00:%02d:00Z', $index),
            'settled_at' => sprintf('2026-01-01T00:%02d:01Z', $index),
        ];
    }
    $roundTransport = new QueueTransport([new HttpResponse(200, json_encode($rows, JSON_THROW_ON_ERROR))]);
    $simulationResponses = array_fill(0, 20, new HttpResponse(201, ''));
    $simulationTransport = new QueueTransport($simulationResponses);
    $service = new ColumnResearchService(
        new SupabaseRoundRepository(new RetryingHttpClient($roundTransport, 1, 0), 'https://project.supabase.co', 'sb_secret_test_key'),
        new SupabaseSimulationRepository(new RetryingHttpClient($simulationTransport, 1, 0), 'https://project.supabase.co', 'sb_secret_test_key')
    );
    $evaluations = $service->evaluateStrategies('configured-table', 30, 100, 5, 12);
    assertSameValue(20, count($evaluations), 'Each hypothesis/mode pair must be returned independently.');
    assertSameValue(20, count($simulationTransport->calls), 'Every separate evaluation must be persisted.');
    $first = json_decode((string) $simulationTransport->calls[0]['body'], true, 512, JSON_THROW_ON_ERROR)[0];
    assertSameValue('virtual_only', $first['mode'], 'Persisted run must be virtual-only.');
    assertSameValue('strategy_lab_walk_forward', $first['metrics']['evaluation_type'], 'Persisted metrics must identify walk-forward research.');
    assertTrue(isset($first['metrics']['historical_analysis']), 'Persisted run must include the descriptive column analysis.');
    assertTrue(isset($first['metrics']['latest_observed_round_id']), 'Persisted run must identify its latest observed input.');
});

$test('admin dashboard suspends live analysis when the source snapshot is stale', static function (): void {
    $roundTransport = new QueueTransport([new HttpResponse(200, '[]')]);
    $simulationTransport = new QueueTransport([new HttpResponse(200, '[]')]);
    $roundRepository = new SupabaseRoundRepository(
        new RetryingHttpClient($roundTransport, 1, 0),
        'https://project.supabase.co',
        'sb_secret_test_key'
    );
    $simulationRepository = new SupabaseSimulationRepository(
        new RetryingHttpClient($simulationTransport, 1, 0),
        'https://project.supabase.co',
        'sb_secret_test_key'
    );
    $controller = new AdminDashboardController(
        str_repeat('a', 40),
        $roundRepository,
        $simulationRepository,
        new ArrayRoundsSource([
            fixtureRound('stale-admin', 1, 'red', 'odd', '2026-01-01T00:00:00Z', '2026-01-01T00:00:01Z'),
        ]),
        'configured-table'
    );
    ob_start();
    @$controller->show('Bearer ' . str_repeat('a', 40));
    $payload = json_decode((string) ob_get_clean(), true, 512, JSON_THROW_ON_ERROR);
    assertSameValue(false, $payload['source']['fresh'], 'Stale source response must be marked stale.');
    assertSameValue(true, $payload['analysis']['suspended'], 'Private dashboard analysis must fail closed on stale input.');
    assertSameValue(null, $payload['analysis']['window'], 'No current analysis should be computed from stale source data.');
    assertSameValue(1, count($roundTransport->calls), 'Stale dashboard request must not load the analysis history.');
    assertSameValue(true, $payload['research']['projection_enabled'], 'Dashboard must indicate research projection support.');
    assertSameValue(null, $payload['research']['next_round_projection'], 'Dashboard must suspend projection generation on stale source data.');
});

$test('migration declares uniqueness, integrity constraints, and indexes', static function (): void {
    $migration = file_get_contents(dirname(__DIR__) . '/supabase/migrations/202612060001_create_roulette_rounds.sql');
    assertTrue(is_string($migration), 'Migration must be readable.');
    assertTrue(str_contains($migration, 'round_id text PRIMARY KEY'), 'Round ID must be unique.');
    assertTrue(str_contains($migration, 'number BETWEEN 0 AND 36'), 'Number range must be constrained.');
    assertTrue(str_contains($migration, 'roulette_rounds_table_settled_idx'), 'Chronological lookup index must exist.');

    $columnMigration = file_get_contents(dirname(__DIR__) . '/supabase/migrations/202612060002_add_column_no.sql');
    assertTrue(is_string($columnMigration), 'Column migration must be readable.');
    assertTrue(str_contains($columnMigration, 'column_no smallint'), 'Column number must be stored as a small integer.');
    assertTrue(str_contains($columnMigration, 'GENERATED ALWAYS AS'), 'Column number should be derived by the database from the winning number.');
    assertTrue(str_contains($columnMigration, 'roulette_rounds_column_integrity'), 'Column must be checked against the winning number.');
    assertTrue(str_contains($columnMigration, 'roulette_rounds_table_column_settled_idx'), 'Column history lookup should be indexed.');
    $simulationMigration = file_get_contents(dirname(__DIR__) . '/supabase/migrations/202612060003_create_simulation_runs.sql');
    assertTrue(is_string($simulationMigration), 'Simulation migration must be readable.');
    assertTrue(str_contains($simulationMigration, "CHECK (mode = 'virtual_only')"), 'Only virtual simulations may be persisted.');
    assertTrue(str_contains($simulationMigration, 'jsonb_typeof(records) = \'array\''), 'Audit records must be stored as a JSON array.');

    assertTrue(str_contains($simulationMigration, 'simulation_id text PRIMARY KEY'), 'The existing simulation table provides the durable idempotency key.');
});

$test('collector is disabled when no enable flag is configured', static function (): void {
    $names = ['COLLECTOR_ENABLED', 'SUPABASE_URL', 'SUPABASE_SERVICE_ROLE_KEY'];
    $previous = [];
    foreach ($names as $name) {
        $previous[$name] = getenv($name);
    }

    try {
        putenv('COLLECTOR_ENABLED');
        putenv('SUPABASE_URL');
        putenv('SUPABASE_SERVICE_ROLE_KEY');
        assertSameValue(false, RouletteEngine\Support\CollectorConfig::fromEnvironment()->enabled, 'Default collector state must be disabled.');
        putenv('COLLECTOR_ENABLED=true');
        $error = assertThrows(
            InvalidArgumentException::class,
            static fn () => RouletteEngine\Support\CollectorConfig::fromEnvironment(),
            'Enabling without Supabase credentials must fail closed'
        );
        assertTrue(!str_contains($error->getMessage(), 'SERVICE_ROLE_KEY='), 'Configuration errors must not expose key values.');
    } finally {
        foreach ($previous as $name => $value) {
            putenv($value === false ? $name : $name . '=' . $value);
        }
    }
});

$port = random_int(20000, 45000);
$command = sprintf(
    '%s -S 127.0.0.1:%d -t %s %s',
    escapeshellarg(PHP_BINARY),
    $port,
    escapeshellarg(dirname(__DIR__) . '/public'),
    escapeshellarg(dirname(__DIR__) . '/public/router.php')
);
$process = proc_open($command, [
    0 => ['pipe', 'r'],
    1 => ['pipe', 'w'],
    2 => ['pipe', 'w'],
], $pipes);

if (!is_resource($process)) {
    throw new RuntimeException('Could not start PHP built-in server.');
}

fclose($pipes[0]);
stream_set_blocking($pipes[1], false);
stream_set_blocking($pipes[2], false);

try {
    $baseUrl = "http://127.0.0.1:{$port}";
    $health = false;
    for ($attempt = 0; $attempt < 50; $attempt++) {
        $health = @file_get_contents($baseUrl . '/health');
        if ($health !== false) {
            break;
        }
        usleep(100_000);
    }
    assertSameValue(['status' => 'ok'], json_decode($health === false ? '' : $health, true), 'GET /health payload.');

    $status = file_get_contents($baseUrl . '/status');
    $statusPayload = json_decode($status === false ? '' : $status, true);
    assertSameValue('ok', $statusPayload['status'] ?? null, 'GET /status status.');
    assertSameValue('roulette-engine', $statusPayload['application'] ?? null, 'GET /status application.');
    assertSameValue(PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION, $statusPayload['php_version'] ?? null, 'GET /status PHP version.');
    assertTrue(!array_key_exists('supabase_service_role_key', $statusPayload ?? []), 'Status must not expose credentials.');

    $context = stream_context_create(['http' => ['ignore_errors' => true]]);
    $notFound = file_get_contents($baseUrl . '/unknown', false, $context);
    assertTrue(is_string($notFound), 'Unknown route should return an error payload.');
    assertTrue(str_contains($http_response_header[0] ?? '', '404'), 'Unknown route should return HTTP 404.');
    $postContext = stream_context_create([
        'http' => [
            'method' => 'POST',
            'ignore_errors' => true,
            'header' => "Content-Type: application/json\r\n",
            'content' => '{}',
        ],
    ]);
    $researchResponse = file_get_contents($baseUrl . '/admin/research', false, $postContext);
    assertTrue(is_string($researchResponse), 'Research route should return an unauthorized response without credentials.');
    assertTrue(str_contains($http_response_header[0] ?? '', '401'), 'Research route must require Bearer authorization.');
    $passed++;
    echo "PASS existing health/status routes and unknown-route 404\n";
} finally {
    proc_terminate($process);
    foreach ([1, 2] as $index) {
        if (isset($pipes[$index]) && is_resource($pipes[$index])) {
            fclose($pipes[$index]);
        }
    }
    proc_close($process);
}

echo "RESULT {$passed} test cases passed\n";
