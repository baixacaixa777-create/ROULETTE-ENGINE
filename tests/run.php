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
use RouletteEngine\Telegram\TelegramEventPublisher;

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

/** Simulates acknowledgement of a decision write, strictly after the fixture's base result. */
function confirmFixtureDecision(array $state, Round $base): array
{
    if (is_array($state['pending'] ?? null)) {
        $state['pending']['recorded_at'] = $base->settledAt->modify('+1 microsecond')->format('Y-m-d\TH:i:s.uP');
    }
    return $state;
}

/** @param list<int> $numbers @return list<Round> Synthetic observations only. */
function syntheticRounds(array $numbers, string $prefix = 'synthetic'): array
{
    $origin = new DateTimeImmutable('2026-01-01T00:00:00Z');
    $rounds = [];
    foreach ($numbers as $index => $number) {
        $time = $origin->modify('+' . ($index * 60) . ' seconds');
        $rounds[] = new Round(
            $prefix . '-' . $index,
            'configured-table',
            $number,
            $number === 0 ? null : (($number - 1) % 3) + 1,
            $number === 0 ? 'green' : (in_array($number, [1, 3, 5, 7, 9, 12, 14, 16, 18, 19, 21, 23, 25, 27, 30, 32, 34, 36], true) ? 'red' : 'black'),
            $number === 0 ? 'zero' : ($number % 2 === 0 ? 'even' : 'odd'),
            $time,
            $time->modify('+1 second')
        );
    }
    return $rounds;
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

$test('health controller explicitly suppresses the response body for HEAD', static function (): void {
    $controller = new RouletteEngine\Http\HealthController();
    ob_start();
    $controller->health(true);
    $headBody = ob_get_clean();
    ob_start();
    $controller->health();
    $getBody = ob_get_clean();
    assertSameValue('', $headBody, 'Headers-only health must not generate a response body.');
    assertSameValue('{"status":"ok"}', $getBody, 'GET health retains the existing JSON body.');
});

$test('daily report calendar closes at Sao Paulo midnight and identifies missed dates', static function (): void {
    $calendar = new \RouletteEngine\Support\DailyReportCalendar();
    $before = new DateTimeImmutable('2026-12-07T02:59:59Z');
    $after = new DateTimeImmutable('2026-12-07T03:00:00Z');
    assertSameValue('2026-12-05', $calendar->lastCompletedDate($before), 'Before midnight the previous local day remains open.');
    assertSameValue('2026-12-06', $calendar->lastCompletedDate($after), 'At midnight yesterday becomes due.');
    $period = $calendar->period('2026-12-06');
    assertSameValue('2026-12-06T03:00:00+00:00', $period['start']->format(DATE_ATOM), 'Period begins at local midnight.');
    assertSameValue('2026-12-07T03:00:00+00:00', $period['end']->format(DATE_ATOM), 'Period ends at local midnight.');
    assertSameValue(['2026-12-04', '2026-12-05', '2026-12-06'], $calendar->dueDates('2026-12-03', $after), 'Missed dates are chronological.');
    assertSameValue([], $calendar->dueDates('2026-12-06', $after), 'A completed date is not repeated.');
});

$test('delivery state permits retries only after confirmed failure', static function (): void {
    $class = \RouletteEngine\Telegram\DeliveryState::class;
    assertSameValue('SENDING', $class::transition('PENDING', 'SENDING'), 'Pending can be claimed for sending.');
    assertSameValue('FAILED', $class::transition('SENDING', 'FAILED'), 'A confirmed failure can be recorded.');
    assertSameValue('SENDING', $class::transition('FAILED', 'SENDING'), 'A confirmed failure can be retried.');
    assertSameValue('SENT', $class::transition('SENDING', 'SENT'), 'A confirmed delivery is final.');
    assertSameValue('UNKNOWN', $class::afterInterruptedAttempt('SENDING'), 'Interrupted delivery is uncertain.');
    assertThrows(LogicException::class, static fn () => $class::transition('UNKNOWN', 'SENDING'), 'Uncertain delivery must not be retried automatically.');
    assertThrows(LogicException::class, static fn () => $class::transition('SENT', 'SENDING'), 'Confirmed delivery must not be repeated.');
});

$test('daily cycle summary uses Sao Paulo boundaries and preserves pending cycles', static function (): void {
    $summary = new \RouletteEngine\Roulette\Statistics\DailyCycleSummary();
    $states = [
        ['last_processed_round_id' => 'before', 'last_settled_at' => '2026-12-07T02:59:59Z', 'last_events' => [], 'pending' => null],
        ['last_processed_round_id' => 'direct', 'last_settled_at' => '2026-12-07T03:00:00Z', 'last_events' => [['type' => 'direct', 'mode_id' => 'modo_duplo']], 'pending' => null],
        ['last_processed_round_id' => 'g1', 'last_settled_at' => '2026-12-08T02:59:58Z', 'last_events' => [['type' => 'g1', 'mode_id' => 'modo_duplo'], ['type' => 'red', 'mode_id' => 'other']], 'pending' => null],
        ['last_processed_round_id' => 'pending', 'last_settled_at' => '2026-12-08T02:59:59Z', 'last_events' => [], 'pending' => ['based_on_round_id' => 'pending']],
        ['last_processed_round_id' => 'after', 'last_settled_at' => '2026-12-08T03:00:00Z', 'last_events' => [['type' => 'red', 'mode_id' => 'modo_duplo']], 'pending' => null],
    ];
    $result = $summary->summarize('2026-12-07', $states);
    assertSameValue(['wins_direct' => 1, 'wins_g1' => 1, 'losses' => 0, 'inconclusive' => 0], $result['counts'], 'Only double-mode outcomes within the local day count.');
    assertSameValue(['based_on_round_id' => 'pending'], $result['pending_at_close'], 'Pending work remains pending across midnight.');
    assertSameValue(1, (int) $result['hit_rate'], 'Hit rate uses resolved cycles only.');
    try {
        $summary->summarize('2026-12-07', [$states[1], $states[1]]);
        throw new RuntimeException('Duplicate checkpoints must be rejected.');
    } catch (InvalidArgumentException) {
        // Expected: duplicate checkpoints would overcount.
    }
});

$test('daily cycle summary rejects ambiguous and invalid checkpoint timestamps', static function (): void {
    $summary = new \RouletteEngine\Roulette\Statistics\DailyCycleSummary();
    foreach (['', 'now', '2026-12-07T03:00:00', '2026-02-30T03:00:00Z'] as $timestamp) {
        $checkpoint = ['last_processed_round_id' => 'fixture', 'last_settled_at' => $timestamp, 'last_events' => []];
        assertThrows(InvalidArgumentException::class, static fn () => $summary->summarize('2026-12-07', [$checkpoint]), 'Invalid or ambiguous timestamps must not enter daily counts.');
    }
    $checkpoint = ['last_processed_round_id' => 'fixture', 'last_settled_at' => '2026-12-07T00:00:00-03:00', 'last_events' => [['type' => 'direct', 'mode_id' => 'modo_duplo']]];
    assertSameValue(1, $summary->summarize('2026-12-07', [$checkpoint])['counts']['wins_direct'], 'Explicit offsets are accepted and converted to the local reporting period.');
});

$test('daily cycle summary validates checkpoints outside the requested day', static function (): void {
    $summary = new \RouletteEngine\Roulette\Statistics\DailyCycleSummary();
    $checkpoint = [
        'last_processed_round_id' => 'round-1',
        'last_settled_at' => '2026-12-08T04:00:00+00:00',
        'last_events' => [],
        'pending' => null,
    ];
    foreach ([
        'not-a-checkpoint',
        array_replace($checkpoint, ['last_events' => [['type' => '']]]),
        array_replace($checkpoint, ['last_events' => ['invalid']]),
        array_replace($checkpoint, ['pending' => 'invalid']),
    ] as $invalid) {
        assertThrows(InvalidArgumentException::class, static fn () => $summary->summarize('2026-12-06', [$invalid]), 'Corrupt checkpoints must not be ignored outside the report period.');
    }
});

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
    $keyboard = $formatter->inlineKeyboard();
    assertSameValue('🪶 JOGUE AQUI 🎰', $keyboard['inline_keyboard'][0][0]['text'], 'The play button uses the CORVO identity.');
    assertSameValue(
        'https://www.tanobolso.vip/?inviteCode=C555694A7494&modal=register',
        $keyboard['inline_keyboard'][0][0]['url'],
        'The play button must preserve the exact affiliate URL.'
    );
    assertSameValue(2, count($keyboard['inline_keyboard'][1]), 'Configured statistics and methodology links remain in a separate row.');

    $transport = new QueueTransport([new HttpResponse(200, '{"ok":true}')]);
    $service = new TelegramService(new RetryingHttpClient($transport, 1, 0), 'test-token', 'test-chat');
    $service->publishHtml($html, $formatter->inlineKeyboard());
    $payload = json_decode((string) $transport->calls[0]['body'], true, 512, JSON_THROW_ON_ERROR);
    assertSameValue('HTML', $payload['parse_mode'], 'Telegram request must request HTML parsing.');
    assertSameValue($keyboard, $payload['reply_markup'], 'Telegram request must include the full inline keyboard without changing the URL.');
});

$test('Telegram play button is available without optional links', static function (): void {
    $keyboard = (new TelegramFormatter())->inlineKeyboard();
    assertSameValue(1, count($keyboard['inline_keyboard']), 'The play button remains available on its own when optional URLs are unset.');
    assertSameValue(1, count($keyboard['inline_keyboard'][0]), 'The play button has its own full-width row.');
    assertSameValue('🪶 JOGUE AQUI 🎰', $keyboard['inline_keyboard'][0][0]['text'], 'The public button has the requested text.');
    assertSameValue(
        'https://www.tanobolso.vip/?inviteCode=C555694A7494&modal=register',
        $keyboard['inline_keyboard'][0][0]['url'],
        'The affiliate parameters must remain intact.'
    );
});

$test('Telegram sticker assets are static 512px WebP files below the upload limit', static function (): void {
    $directory = dirname(__DIR__) . '/assets/telegram/stickers';
    foreach (['projection.webp', 'g1-pending.webp', 'direct-win.webp', 'red.webp'] as $filename) {
        $path = $directory . '/' . $filename;
        assertTrue(is_file($path), 'Each supplied event must have its packaged sticker.');
        assertTrue(filesize($path) <= 512 * 1024, 'Sticker must remain within Telegram upload size.');
        $image = getimagesize($path);
        assertTrue(is_array($image), 'Sticker must be a readable image.');
        assertSameValue([512, 512, IMAGETYPE_WEBP], [$image[0], $image[1], $image[2]], 'Sticker must be 512x512 WebP.');
    }
});

$test('Telegram source outage asset is the packaged 512px PNG', static function (): void {
    $path = dirname(__DIR__) . '/assets/telegram/notices/source-unavailable.png';
    assertTrue(is_file($path), 'Source outage image must be available in the packaged assets.');
    assertTrue(filesize($path) <= 10 * 1024 * 1024, 'Source outage photo must fit the Telegram upload limit.');
    $image = getimagesize($path);
    assertTrue(is_array($image), 'Source outage image must be readable.');
    assertSameValue([512, 512, IMAGETYPE_PNG], [$image[0], $image[1], $image[2]], 'Source outage image retains its original format and dimensions.');
});

$test('Telegram source outage sends only the photo and a lightning reaction', static function (): void {
    $transport = new QueueTransport([
        new HttpResponse(200, '{"ok":true,"result":{"message_id":91}}'),
        new HttpResponse(200, '{"ok":true,"result":true}'),
    ]);
    $publisher = new TelegramEventPublisher(
        new TelegramService(new RetryingHttpClient($transport, 1, 0), 'test-token', 'test-chat'),
        dirname(__DIR__) . '/assets/telegram/stickers'
    );
    $photo = dirname(__DIR__) . '/assets/telegram/notices/source-unavailable.png';
    $publisher->publishSourceUnavailable($photo);
    assertSameValue(2, count($transport->calls), 'Exactly one photo and one reaction are attempted.');
    assertTrue(str_ends_with($transport->calls[0]['url'], '/sendPhoto'), 'The alert is a photo, not a text or sticker.');
    assertTrue(str_starts_with($transport->calls[0]['headers']['Content-Type'], 'multipart/form-data; boundary='), 'Photo uses multipart upload.');
    $body = $transport->calls[0]['body'];
    assertTrue(str_contains($body, 'name="photo"; filename="source-unavailable.png"'), 'Photo uses the Telegram photo field.');
    assertTrue(str_contains($body, "Content-Type: image/png\r\n"), 'Photo uses the PNG content type.');
    assertTrue(str_contains($body, file_get_contents($photo)), 'The exact packaged image is uploaded.');
    assertSameValue(0, preg_match('/\r\nContent-Disposition: form-data; name="(?:caption|text|reply_markup)"/', $body), 'The photo has no caption, text, or button.');
    assertTrue(str_ends_with($transport->calls[1]['url'], '/setMessageReaction'), 'Photo receives a reaction, not a second message.');
    $reaction = json_decode($transport->calls[1]['body'], true, 32, JSON_THROW_ON_ERROR);
    assertSameValue(91, $reaction['message_id'], 'Reaction targets the sent photo.');
    assertSameValue([['type' => 'emoji', 'emoji' => '⚡']], $reaction['reaction'], 'Reaction uses the Telegram-supported alert emoji.');
});

$test('Telegram source outage does not fall back to text if the photo or reaction fails', static function (): void {
    $photo = dirname(__DIR__) . '/assets/telegram/notices/source-unavailable.png';
    $failures = [];
    $transport = new QueueTransport([
        new HttpResponse(200, '{"ok":true,"result":{"message_id":92}}'),
        new HttpResponse(400, '{"ok":false}'),
    ]);
    $publisher = new TelegramEventPublisher(
        new TelegramService(new RetryingHttpClient($transport, 1, 0), 'test-token', 'test-chat'),
        dirname(__DIR__) . '/assets/telegram/stickers',
        static function (string $stage, Throwable $exception) use (&$failures): void { $failures[] = $stage; }
    );
    $publisher->publishSourceUnavailable($photo);
    assertSameValue(['reaction'], $failures, 'Reaction errors are reported without replacing the photo.');
    assertSameValue(2, count($transport->calls), 'Reaction failure sends no additional message.');

    $transport = new QueueTransport([new HttpResponse(400, '{"ok":false}')]);
    $publisher = new TelegramEventPublisher(
        new TelegramService(new RetryingHttpClient($transport, 1, 0), 'test-token', 'test-chat'),
        dirname(__DIR__) . '/assets/telegram/stickers'
    );
    assertThrows(HttpException::class, static fn () => $publisher->publishSourceUnavailable($photo), 'Photo failure must be reported to the worker.');
    assertSameValue(1, count($transport->calls), 'Photo failure does not send a text fallback.');

    $transport = new QueueTransport([]);
    $service = new TelegramService(new RetryingHttpClient($transport, 1, 0), 'test-token', 'test-chat');
    assertThrows(RuntimeException::class, static fn () => $service->publishPhoto(dirname(__DIR__) . '/nonexistent-photo.png'), 'A missing photo is rejected without a request.');
    assertThrows(RuntimeException::class, static fn () => $service->publishPhoto(dirname(__DIR__) . '/assets/telegram/stickers/red.webp'), 'An unexpected image format is rejected.');
    assertSameValue([], $transport->calls, 'Invalid photos do not send a Telegram message.');
});

$test('Telegram source outage skips reactions on unusable IDs and shares message pacing', static function (): void {
    $now = 5_000_000_000;
    $delays = [];
    $transport = new QueueTransport([
        new HttpResponse(200, '{"ok":true,"result":{"message_id":93}}'),
        new HttpResponse(200, '{"ok":true,"result":true}'),
        new HttpResponse(200, '{"ok":true,"result":{"message_id":0}}'),
    ]);
    $publisher = new TelegramEventPublisher(
        new TelegramService(new RetryingHttpClient($transport, 1, 0), 'test-token', 'test-chat'),
        dirname(__DIR__) . '/assets/telegram/stickers',
        null,
        static function () use (&$now): int { return $now; },
        static function (int $microseconds) use (&$now, &$delays): void {
            $delays[] = $microseconds;
            $now += $microseconds * 1_000;
        }
    );
    $publisher->publish('g1', '<b>Fixture</b>', []);
    $publisher->publishSourceUnavailable(dirname(__DIR__) . '/assets/telegram/notices/source-unavailable.png');
    assertSameValue([1_000_000], $delays, 'The outage photo shares the event publisher pacing.');
    assertSameValue(3, count($transport->calls), 'A zero photo ID cannot be reacted to.');
    assertTrue(str_ends_with($transport->calls[2]['url'], '/sendPhoto'), 'The only outage message is the photo.');
});

$test('Worker keeps source unavailability silent', static function (): void {
    $worker = file_get_contents(dirname(__DIR__) . '/bin/collector-worker.php');
    assertTrue(is_string($worker), 'Worker source must be readable.');
    assertTrue(!str_contains($worker, '->publishSourceUnavailable('), 'Source outages do not send photos.');
    assertTrue(!str_contains($worker, '->apiUnavailable('), 'Source outages do not send text notices.');
    assertTrue(str_contains($worker, '$retryDelaySeconds * 2'), 'Unavailable cycles use progressive retry delays.');
});

$test('Telegram operational stickers precede text and both receive the selected reaction', static function (): void {
    $directory = dirname(__DIR__) . '/assets/telegram/stickers';
    $cases = [
        'projection' => ['projection.webp', '👀'],
        'g1_pending' => ['g1-pending.webp', '🤔'],
        'direct' => ['direct-win.webp', '🎉'],
        'red' => ['red.webp', '😢'],
    ];
    foreach ($cases as $event => [$filename, $emoji]) {
        $transport = new QueueTransport([
            new HttpResponse(200, '{"ok":true,"result":{"message_id":101}}'),
            new HttpResponse(200, '{"ok":true,"result":{"message_id":102}}'),
            new HttpResponse(200, '{"ok":true,"result":true}'),
            new HttpResponse(200, '{"ok":true,"result":true}'),
        ]);
        $service = new TelegramService(new RetryingHttpClient($transport, 1, 0), 'test-token', 'test-chat');
        $publisher = new TelegramEventPublisher($service, $directory);
        $keyboard = (new TelegramFormatter())->inlineKeyboard();
        $publisher->publish($event, '<b>Fixture</b>', $keyboard);

        assertSameValue(4, count($transport->calls), 'One sticker, text, and two reactions are sent.');
        assertTrue(str_ends_with($transport->calls[0]['url'], '/sendSticker'), 'Sticker is sent first.');
        assertTrue(str_starts_with($transport->calls[0]['headers']['Content-Type'], 'multipart/form-data; boundary='), 'Sticker is a multipart upload.');
        assertTrue(str_contains($transport->calls[0]['body'], file_get_contents($directory . '/' . $filename)), 'The event uploads its own packaged artwork.');
        assertTrue(str_ends_with($transport->calls[1]['url'], '/sendMessage'), 'Text is sent after the sticker.');
        $message = json_decode($transport->calls[1]['body'], true, 32, JSON_THROW_ON_ERROR);
        assertSameValue($keyboard, $message['reply_markup'], 'The play button remains attached to the text.');
        foreach ([2 => 101, 3 => 102] as $index => $id) {
            assertTrue(str_ends_with($transport->calls[$index]['url'], '/setMessageReaction'), 'The reaction is sent after both messages.');
            $reaction = json_decode($transport->calls[$index]['body'], true, 32, JSON_THROW_ON_ERROR);
            assertSameValue($id, $reaction['message_id'], 'Reaction targets the correct Telegram message ID.');
            assertSameValue([['type' => 'emoji', 'emoji' => $emoji]], $reaction['reaction'], 'Reaction matches the event.');
        }
    }
});

$test('Telegram G1 win and cycle report use only text and a reaction', static function (): void {
    foreach (['g1' => '🤝', 'cycle_report' => '🫡'] as $event => $emoji) {
        $transport = new QueueTransport([
            new HttpResponse(200, '{"ok":true,"result":{"message_id":201}}'),
            new HttpResponse(200, '{"ok":true,"result":true}'),
        ]);
        $publisher = new TelegramEventPublisher(
            new TelegramService(new RetryingHttpClient($transport, 1, 0), 'test-token', 'test-chat'),
            dirname(__DIR__) . '/assets/telegram/stickers'
        );
        $publisher->publish($event, '<b>Fixture</b>', (new TelegramFormatter())->inlineKeyboard());
        assertSameValue(2, count($transport->calls), 'No sticker is sent for G1 win or report.');
        assertTrue(str_ends_with($transport->calls[0]['url'], '/sendMessage'), 'Text is sent first.');
        assertTrue(str_ends_with($transport->calls[1]['url'], '/setMessageReaction'), 'Only the text is reacted to.');
        $reaction = json_decode($transport->calls[1]['body'], true, 32, JSON_THROW_ON_ERROR);
        assertSameValue([['type' => 'emoji', 'emoji' => $emoji]], $reaction['reaction'], 'Text has the event reaction.');
    }
});

$test('Telegram spaces message attempts even across different events', static function (): void {
    $now = 5_000_000_000;
    $delays = [];
    $transport = new QueueTransport([
        new HttpResponse(200, '{"ok":true,"result":{"message_id":211}}'),
        new HttpResponse(200, '{"ok":true,"result":true}'),
        new HttpResponse(200, '{"ok":true,"result":{"message_id":212}}'),
        new HttpResponse(200, '{"ok":true,"result":true}'),
    ]);
    $publisher = new TelegramEventPublisher(
        new TelegramService(new RetryingHttpClient($transport, 1, 0), 'test-token', 'test-chat'),
        dirname(__DIR__) . '/assets/telegram/stickers',
        null,
        static function () use (&$now): int { return $now; },
        static function (int $microseconds) use (&$now, &$delays): void {
            $delays[] = $microseconds;
            $now += $microseconds * 1_000;
        }
    );
    $publisher->publish('g1', '<b>Fixture</b>', []);
    $publisher->publish('cycle_report', '<b>Fixture</b>', []);
    assertSameValue([1_000_000], $delays, 'Messages in the same chat must be spaced by one second.');
});

$test('Telegram pacing starts after the source freshness check', static function (): void {
    $now = 8_000_000_000;
    $delays = [];
    $checks = 0;
    $transport = new QueueTransport([
        new HttpResponse(200, '{"ok":true,"result":{"message_id":221}}'),
        new HttpResponse(200, '{"ok":true,"result":{"message_id":222}}'),
        new HttpResponse(200, '{"ok":true,"result":true}'),
        new HttpResponse(200, '{"ok":true,"result":true}'),
    ]);
    $publisher = new TelegramEventPublisher(
        new TelegramService(new RetryingHttpClient($transport, 1, 0), 'test-token', 'test-chat'),
        dirname(__DIR__) . '/assets/telegram/stickers',
        null,
        static function () use (&$now): int { return $now; },
        static function (int $microseconds) use (&$now, &$delays): void {
            $delays[] = $microseconds;
            $now += $microseconds * 1_000;
        }
    );
    $publisher->publish('projection', '<b>Fixture</b>', [], static function () use (&$now, &$checks): bool {
        if (++$checks === 1) {
            $now += 3_000_000_000;
        }
        return true;
    });
    assertSameValue([1_000_000], $delays, 'A slow source check must not cause back-to-back sticker and text sends.');
    assertSameValue(2, $checks, 'Source is rechecked after the pacing delay.');
});

$test('Telegram sticker and reaction failures do not suppress operational text', static function (): void {
    $failures = [];
    $transport = new QueueTransport([
        new HttpResponse(400, '{"ok":false}'),
        new HttpResponse(200, '{"ok":true,"result":{"message_id":202}}'),
        new HttpResponse(400, '{"ok":false}'),
    ]);
    $publisher = new TelegramEventPublisher(
        new TelegramService(new RetryingHttpClient($transport, 1, 0), 'test-token', 'test-chat'),
        dirname(__DIR__) . '/assets/telegram/stickers',
        static function (string $stage, Throwable $exception) use (&$failures): void { $failures[] = $stage; }
    );
    $publisher->publish('direct', '<b>Fixture</b>', []);
    assertSameValue(['sticker', 'reaction'], $failures, 'Auxiliary failures are reported independently.');
    assertTrue(str_ends_with($transport->calls[1]['url'], '/sendMessage'), 'Text is still sent after sticker failure.');
    assertSameValue(202, json_decode($transport->calls[2]['body'], true, 32, JSON_THROW_ON_ERROR)['message_id'], 'The text still receives a reaction attempt.');
});

$test('Telegram attempts both reactions independently and ignores unusable IDs', static function (): void {
    $failures = [];
    $transport = new QueueTransport([
        new HttpResponse(200, '{"ok":true,"result":{"message_id":301}}'),
        new HttpResponse(200, '{"ok":true,"result":{"message_id":302}}'),
        new HttpResponse(400, '{"ok":false}'),
        new HttpResponse(200, '{"ok":true,"result":true}'),
    ]);
    $publisher = new TelegramEventPublisher(
        new TelegramService(new RetryingHttpClient($transport, 1, 0), 'test-token', 'test-chat'),
        dirname(__DIR__) . '/assets/telegram/stickers',
        static function (string $stage, Throwable $exception) use (&$failures): void { $failures[] = $stage; }
    );
    $publisher->publish('direct', '<b>Fixture</b>', []);
    assertSameValue(['reaction'], $failures, 'One failed reaction must not prevent the other.');
    assertSameValue(302, json_decode($transport->calls[3]['body'], true, 32, JSON_THROW_ON_ERROR)['message_id'], 'The text reaction is still attempted.');

    $transport = new QueueTransport([
        new HttpResponse(200, '{"ok":true,"result":{"message_id":0}}'),
        new HttpResponse(200, '{"ok":true,"result":{"message_id":303}}'),
        new HttpResponse(200, '{"ok":true,"result":true}'),
    ]);
    $publisher = new TelegramEventPublisher(
        new TelegramService(new RetryingHttpClient($transport, 1, 0), 'test-token', 'test-chat'),
        dirname(__DIR__) . '/assets/telegram/stickers'
    );
    $publisher->publish('direct', '<b>Fixture</b>', []);
    assertSameValue(3, count($transport->calls), 'Message ID zero is not used in a reaction.');
    assertSameValue(303, json_decode($transport->calls[2]['body'], true, 32, JSON_THROW_ON_ERROR)['message_id'], 'A valid message ID is still reacted to.');
});

$test('Telegram stale projections remove their sticker and never send obsolete text', static function (): void {
    $transport = new QueueTransport([
        new HttpResponse(200, '{"ok":true,"result":{"message_id":401}}'),
        new HttpResponse(200, '{"ok":true,"result":true}'),
    ]);
    $publisher = new TelegramEventPublisher(
        new TelegramService(new RetryingHttpClient($transport, 1, 0), 'test-token', 'test-chat'),
        dirname(__DIR__) . '/assets/telegram/stickers'
    );
    $checks = 0;
    $publisher->publish('projection', '<b>Fixture</b>', [], static function () use (&$checks): bool {
        return ++$checks === 1;
    });
    assertSameValue(2, count($transport->calls), 'Stale event only sends and then removes its sticker.');
    assertTrue(str_ends_with($transport->calls[1]['url'], '/deleteMessage'), 'Already-sent stale sticker is removed when possible.');
    assertSameValue(401, json_decode($transport->calls[1]['body'], true, 32, JSON_THROW_ON_ERROR)['message_id'], 'The correct sticker is removed.');

    $transport = new QueueTransport([]);
    $publisher = new TelegramEventPublisher(
        new TelegramService(new RetryingHttpClient($transport, 1, 0), 'test-token', 'test-chat'),
        dirname(__DIR__) . '/assets/telegram/stickers'
    );
    $publisher->publish('g1_pending', '<b>Fixture</b>', [], static fn (): bool => false);
    assertSameValue([], $transport->calls, 'A stale event sends nothing.');
});

$test('Telegram freshness errors fail closed and cannot hide text after a sticker error', static function (): void {
    $failures = [];
    $transport = new QueueTransport([
        new HttpResponse(200, '{"ok":true,"result":{"message_id":402}}'),
        new HttpResponse(200, '{"ok":true,"result":true}'),
    ]);
    $publisher = new TelegramEventPublisher(
        new TelegramService(new RetryingHttpClient($transport, 1, 0), 'test-token', 'test-chat'),
        dirname(__DIR__) . '/assets/telegram/stickers',
        static function (string $stage, Throwable $exception) use (&$failures): void { $failures[] = $stage; }
    );
    $checks = 0;
    $publisher->publish('projection', '<b>Fixture</b>', [], static function () use (&$checks): bool {
        if (++$checks === 1) {
            return true;
        }
        throw new RuntimeException('Synthetic source failure.');
    });
    assertSameValue(['freshness'], $failures, 'A source error is reported without exposing its message.');
    assertSameValue(2, count($transport->calls), 'An uncertain source does not allow a stale message.');
    assertTrue(str_ends_with($transport->calls[1]['url'], '/deleteMessage'), 'Sticker cleanup is still attempted.');

    $transport = new QueueTransport([
        new HttpResponse(200, '{"ok":true,"result":{"message_id":403}}'),
        new HttpResponse(200, '{"ok":true,"result":true}'),
    ]);
    $publisher = new TelegramEventPublisher(
        new TelegramService(new RetryingHttpClient($transport, 1, 0), 'test-token', 'test-chat'),
        dirname(__DIR__) . '/nonexistent-sticker-fixture',
        static function (string $stage, Throwable $exception): void { throw new RuntimeException('Synthetic logger failure.'); }
    );
    $publisher->publish('direct', '<b>Fixture</b>', []);
    assertTrue(str_ends_with($transport->calls[0]['url'], '/sendMessage'), 'Missing sticker and failing diagnostics do not suppress the text.');
    assertTrue(str_ends_with($transport->calls[1]['url'], '/setMessageReaction'), 'The text still gets its reaction attempt.');
});

$test('Telegram rejects line breaks in multipart credentials', static function (): void {
    $http = new RetryingHttpClient(new QueueTransport([]), 1, 0);
    assertThrows(InvalidArgumentException::class, static fn () => new TelegramService($http, 'test-token', "test-chat\r\ninjected"), 'Chat IDs cannot inject multipart headers.');
});

$test('Telegram removes a sent sticker when the operational text fails', static function (): void {
    $transport = new QueueTransport([
        new HttpResponse(200, '{"ok":true,"result":{"message_id":501}}'),
        new HttpResponse(200, '{"ok":false}'),
        new HttpResponse(200, '{"ok":true,"result":true}'),
    ]);
    $publisher = new TelegramEventPublisher(
        new TelegramService(new RetryingHttpClient($transport, 1, 0), 'test-token', 'test-chat'),
        dirname(__DIR__) . '/assets/telegram/stickers'
    );
    assertThrows(RuntimeException::class, static fn () => $publisher->publish('direct', '<b>Fixture</b>', []), 'Telegram API failure must not be treated as success.');
    assertSameValue(3, count($transport->calls), 'Text failure triggers sticker cleanup, not a resend.');
    assertTrue(str_ends_with($transport->calls[2]['url'], '/deleteMessage'), 'Orphan sticker is removed when possible.');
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
    assertSameValue(
        '<b>🪶 CORVO DA ROLETA | FREE</b>' . "\n" .
        '━━━━━━━━━━━━━━━━━━' . "\n" .
        '👁️ <b>O CORVO ESTÁ DE OLHO!</b>' . "\n\n" .
        '🎡 Mesa: Immersive Roulette' . "\n" .
        '🟢 Sistema operacional' . "\n" .
        '📡 Monitoramento conectado' . "\n" .
        '🧠 Motor estatístico ativo' . "\n" .
        '🔎 Analisando os últimos resultados...' . "\n\n" .
        '━━━━━━━━━━━━━━━━━━' . "\n" .
        '<i>Nada passa despercebido. 18+ | Jogue com responsabilidade.</i>',
        $message,
        'The complete deploy announcement must remain unchanged.'
    );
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
    assertTrue(str_contains($projection, 'Modo Duplo: <b>2 + 3</b>'), 'Research publication shows the sole double selection.');
    foreach (['risco', 'OOS', 'IC95', 'ROI', 'fixture_strategy', 'vantagem não certificada'] as $private) {
        assertTrue(!str_contains(strtolower($projection), strtolower($private)), 'Public projection must not expose ' . $private . '.');
    }
    assertTrue(str_contains($projection, 'Nada passa despercebido. 18+ | Jogue com responsabilidade.'), 'Research projection uses the user-specified footer.');
});

$test('double-only cycle retains losses and avoids overlapping G1 cycles', static function (): void {
    $cycle = new OperationalCycle();
    $base = fixtureRound('cycle-base', 1, 'red', 'odd', '2026-01-01T00:00:00Z', '2026-01-01T00:00:01Z');
    $state = confirmFixtureDecision($cycle->advance(OperationalCycle::empty(), $base, [2, 3, 1])['state'], $base);
    assertSameValue([2, 3], $state['pending']['double_columns'], 'Projection stores the double selection.');
    assertSameValue(['modo_duplo'], array_keys($state['pending']['modes']), 'Only double mode enters the public cycle.');

    unset($state['pending']['based_on_number']);
    $miss = fixtureRound('cycle-miss', 1, 'red', 'odd', '2026-01-01T00:00:02Z', '2026-01-01T00:00:03Z');
    $transition = $cycle->advance($state, $miss, [1, 2, 3]);
    $state = confirmFixtureDecision($transition['state'], $miss);
    assertSameValue('awaiting_g1', $state['pending']['stage'], 'First miss must keep the pending cycle open for G1.');
    assertSameValue(1, $state['pending']['based_on_number'], 'Legacy persisted cycle state recovers its trigger number.');
    assertSameValue(false, in_array('projection', array_column($transition['events'], 'type'), true), 'Do not replace an unresolved entry.');

    $g1 = fixtureRound('cycle-g1', 5, 'red', 'odd', '2026-01-01T00:00:04Z', '2026-01-01T00:00:05Z');
    $state = $cycle->advance($state, $g1, [2, 3, 1])['state'];
    assertSameValue(1, $state['wins_g1'], 'G1 hit increments the durable cumulative counter.');
    assertSameValue(1, $state['streak'], 'G1 hit increments the win streak.');
    assertSameValue(1, $state['mode_totals']['modo_duplo']['direct_losses'], 'Direct double loss remains recorded after G1.');
    $state = confirmFixtureDecision($state, $g1);
    $directMiss = fixtureRound('cycle-direct-miss', 1, 'red', 'odd', '2026-01-01T00:00:12Z', '2026-01-01T00:00:13Z');
    $state = confirmFixtureDecision($cycle->advance($state, $directMiss, [1, 2, 3])['state'], $directMiss);
    $red = fixtureRound('cycle-red', 4, 'black', 'even', '2026-01-01T00:00:14Z', '2026-01-01T00:00:15Z');
    $transition = $cycle->advance($state, $red, [1, 2, 3]);
    assertSameValue(['red', 'cycle_report', 'projection'], array_column($transition['events'], 'type'), 'Exactly one double RED is followed by a report and next cycle.');
    assertSameValue(1, $transition['state']['wins_g1'], 'Accumulated wins survive RED.');
    assertSameValue(1, $transition['state']['losses'], 'RED increments cumulative losses.');
    assertTrue(!isset($transition['state']['mode_totals']['modo_risco']), 'A new operational cycle does not create risk counters.');
    assertSameValue(0, $transition['state']['streak'], 'RED resets only the current win streak.');
});

$test('double direct hit resolves immediately without a risk-mode cycle', static function (): void {
    $cycle = new OperationalCycle();
    $base = fixtureRound('cycle-double-base', 20, 'black', 'even', '2026-01-01T00:01:00Z', '2026-01-01T00:01:01Z');
    $state = confirmFixtureDecision($cycle->advance(OperationalCycle::empty(), $base, [2, 1, 3])['state'], $base);
    $hit = fixtureRound('cycle-double-hit-22', 22, 'black', 'even', '2026-01-01T00:01:02Z', '2026-01-01T00:01:03Z');
    $transition = $cycle->advance($state, $hit, [1, 2, 3]);
    assertSameValue(1, $transition['state']['wins_direct'], 'Number 22 maps to column 1 and is covered by the 2+1 double projection.');
    assertSameValue(['direct', 'projection'], array_column($transition['events'], 'type'), 'Direct hit closes the cycle and permits the next projection.');
    assertSameValue(['modo_duplo'], array_keys($transition['state']['pending']['modes']), 'The new cycle has one mode only.');
    assertTrue(!isset($transition['state']['mode_totals']['modo_risco']), 'No risk counter is created.');
});

$test('operational cycle suppresses RED across detected source gaps', static function (): void {
    $cycle = new OperationalCycle();
    $base = fixtureRound('gap-base', 7, 'red', 'odd', '2026-01-01T00:00:00Z', '2026-01-01T00:00:01Z');
    $state = confirmFixtureDecision($cycle->advance(OperationalCycle::empty(), $base, [2, 3, 1])['state'], $base);
    $afterGap = fixtureRound('gap-next', 4, 'black', 'even', '2026-01-01T00:03:00Z', '2026-01-01T00:03:01Z');
    $transition = $cycle->advance($state, $afterGap, null, true);
    assertSameValue(0, $transition['state']['losses'], 'A missing interval must not be settled as a RED.');
    assertSameValue(null, $transition['state']['pending'], 'The uncertain cycle must be abandoned.');
    assertSameValue(['gap_reset'], array_column($transition['events'], 'type'), 'Gap handling emits only the reset event without a validated selection.');
});

$test('recovery records only genuinely unresolved cycle transitions', static function (): void {
    $cycle = new OperationalCycle();
    $base = fixtureRound('recovery-base', 7, 'red', 'odd', '2026-01-01T00:00:00Z', '2026-01-01T00:00:01Z');
    $state = confirmFixtureDecision($cycle->advance(OperationalCycle::empty(), $base, [2, 3, 1])['state'], $base);
    $next = fixtureRound('recovery-next', 2, 'black', 'even', '2026-01-01T00:00:02Z', '2026-01-01T00:00:03Z');
    $verified = \RouletteEngine\Collector\RecoveryIntegrity::recordInconclusive($cycle->advance($state, $next, null));
    assertTrue(!isset($verified['state']['recovery_integrity']), 'A verified result must not be marked inconclusive.');
    assertTrue($verified['state']['wins_direct'] === 1, 'A recoverable direct win remains counted.');
    $unverified = \RouletteEngine\Collector\RecoveryIntegrity::recordInconclusive($cycle->advance($state, $next, null, true));
    assertTrue($unverified['state']['recovery_integrity']['inconclusive_count'] === 1, 'Unprovable cycles are recorded.');
    assertTrue($unverified['state']['recovery_integrity']['last_inconclusive']['reason'] === 'unverified_history', 'Gap is recorded as an integrity issue.');
    assertSameValue('recovery-base', $unverified['state']['recovery_integrity']['last_inconclusive']['base_round_id'], 'The inconclusive record retains its base round.');
    assertSameValue('INCONCLUSIVE', $unverified['state']['recovery_integrity']['last_inconclusive']['status'], 'The audit record identifies an inconclusive cycle.');
    assertSameValue($next->settledAt->format(DATE_ATOM), $unverified['state']['recovery_integrity']['last_inconclusive']['observed_settled_at'], 'The audit record retains the observed result time.');
    $replayed = \RouletteEngine\Collector\RecoveryIntegrity::recordInconclusive($unverified);
    assertSameValue(1, $replayed['state']['recovery_integrity']['inconclusive_count'], 'Reprocessing the same transition does not double count it.');
    assertTrue($unverified['state']['wins_direct'] === 0, 'An unprovable result is not counted as a win.');
});

$test('recovery preserves pending state when source continuity is unproven', static function (): void {
    $cycle = new OperationalCycle();
    $base = fixtureRound('hold-base', 7, 'red', 'odd', '2026-01-01T00:00:00Z', '2026-01-01T00:00:01Z');
    $state = confirmFixtureDecision($cycle->advance(OperationalCycle::empty(), $base, [2, 3, 1])['state'], $base);
    $original = $state;
    \RouletteEngine\Collector\RecoveryIntegrity::requirePendingContinuity($state, false);
    \RouletteEngine\Collector\RecoveryIntegrity::requirePendingContinuity($state, true);
    assertSameValue($original, $state, 'Suspension must not modify the pending cycle or checkpoint.');
    \RouletteEngine\Collector\RecoveryIntegrity::requirePendingContinuity(OperationalCycle::empty(), true);
});

$test('recovery verifies snapshot adjacency rather than elapsed time', static function (): void {
    $base = fixtureRound('adj-base', 7, 'red', 'odd', '2026-01-01T00:00:00Z', '2026-01-01T00:00:01Z');
    $next = fixtureRound('adj-next', 2, 'black', 'even', '2026-01-01T01:00:00Z', '2026-01-01T01:00:01Z');
    $later = fixtureRound('adj-later', 3, 'red', 'odd', '2026-01-01T01:00:02Z', '2026-01-01T01:00:03Z');
    $check = \RouletteEngine\Collector\RecoveryIntegrity::consecutiveInSnapshot(...);
    assertTrue($check([$base, $next, $later], $base->roundId, $base->settledAt, $next), 'A long pause alone does not invalidate consecutive source observations.');
    assertTrue(!$check([$base, $next, $later], $base->roundId, $base->settledAt, $later), 'An intervening round prevents treating the later round as the next result.');
    assertTrue(!$check([$next, $later], $base->roundId, $base->settledAt, $next), 'A checkpoint outside the source window cannot prove continuity.');
    assertTrue(!$check([$base, $next], $base->roundId, $next->settledAt, $next), 'The checkpoint timestamp must match.');
});

$test('operational cycle projects immediately after G1 without a fixed cooldown', static function (): void {
    $cycle = new OperationalCycle();
    $base = fixtureRound('cooldown-base', 20, 'black', 'even', '2026-01-01T00:02:00Z', '2026-01-01T00:02:01Z');
    $state = confirmFixtureDecision($cycle->advance(OperationalCycle::empty(), $base, [2, 3, 1])['state'], $base);
    $directMiss = fixtureRound('cooldown-direct-miss', 1, 'red', 'odd', '2026-01-01T00:02:02Z', '2026-01-01T00:02:03Z');
    $state = confirmFixtureDecision($cycle->advance($state, $directMiss, [1, 2, 3])['state'], $directMiss);
    $g1Hit = fixtureRound('cooldown-g1-hit', 5, 'red', 'odd', '2026-01-01T00:02:04Z', '2026-01-01T00:02:05Z');
    $transition = $cycle->advance($state, $g1Hit, [2, 1, 3]);
    $state = $transition['state'];
    assertSameValue(['g1', 'projection'], array_column($transition['events'], 'type'), 'The single G1 finishes before a new projection on the same base.');
    assertSameValue(0, $state['cooldown_rounds'], 'The old cooldown is removed.');
    assertSameValue($g1Hit->roundId, $state['pending']['based_on_round_id'], 'The new cycle starts no later than two outcomes after its predecessor.');
    assertSameValue([], $cycle->advance($state, $g1Hit, [2, 1, 3])['events'], 'Reprocessing the same round cannot replace a pending cycle.');
});

$test('zero followed by zero counts exactly one double RED', static function (): void {
    $cycle = new OperationalCycle();
    $rounds = syntheticRounds([1, 0, 0], 'double-zero');
    $state = confirmFixtureDecision($cycle->advance(OperationalCycle::empty(), $rounds[0], [1, 2])['state'], $rounds[0]);
    $firstZero = $cycle->advance($state, $rounds[1], [2, 3]);
    assertSameValue(['g1_pending'], array_column($firstZero['events'], 'type'), 'Zero loses the direct double attempt and opens G1.');
    assertSameValue(0, $firstZero['state']['losses'], 'A direct miss is not yet a full-cycle RED.');
    $state = confirmFixtureDecision($firstZero['state'], $rounds[1]);
    $secondZero = $cycle->advance($state, $rounds[2], [2, 3]);
    assertSameValue(['red', 'cycle_report', 'projection'], array_column($secondZero['events'], 'type'), 'Second zero closes one double cycle and emits one RED.');
    assertSameValue(1, $secondZero['state']['losses'], 'Exactly one double RED is counted.');
    assertSameValue(1, $secondZero['state']['mode_totals']['modo_duplo']['direct_losses'], 'The direct loss remains visible.');
    assertSameValue(-6, $secondZero['state']['mode_totals']['modo_duplo']['net_units'], 'Both zero losses remain in virtual net units.');
    assertTrue(!isset($secondZero['state']['mode_totals']['modo_risco']), 'Zero cannot create a risk counter.');
    $red = (new TelegramFormatter())->corvoRed(0, null);
    assertTrue(str_contains($red, 'zero (sem coluna)'), 'The public RED identifies zero without inventing a column.');
});

$test('invalid persisted double selections fail closed without scoring', static function (): void {
    $cycle = new OperationalCycle();
    $rounds = syntheticRounds([1, 2], 'invalid-double');
    $state = confirmFixtureDecision($cycle->advance(OperationalCycle::empty(), $rounds[0], [1, 2])['state'], $rounds[0]);
    $state['pending']['modes']['modo_duplo']['columns'] = [2, 2];
    assertThrows(RuntimeException::class, static fn () => $cycle->advance($state, $rounds[1], [1, 2]), 'A corrupted prior selection cannot be scored.');
    assertSameValue(0, $state['wins_direct'], 'Failed validation cannot fabricate a win.');
    assertSameValue(0, $state['losses'], 'Failed validation cannot fabricate a RED.');
    assertThrows(InvalidArgumentException::class, static fn () => (new TelegramFormatter())->corvoProjection(1, [2, 2]), 'Invalid double projections must never be formatted.');
});

$test('unverified or late decisions are never scored as prospective results', static function (): void {
    $cycle = new OperationalCycle();
    $base = fixtureRound('audit-base', 1, 'red', 'odd', '2026-01-01T00:03:00Z', '2026-01-01T00:03:01Z');
    $next = fixtureRound('audit-result', 2, 'black', 'even', '2026-01-01T00:03:02Z', '2026-01-01T00:03:03Z');
    $state = $cycle->advance(OperationalCycle::empty(), $base, [2, 3, 1])['state'];
    $late = $state;
    $late['pending']['recorded_at'] = $next->settledAt->format(DATE_ATOM);
    foreach ([$state, $late] as $unverified) {
        $transition = $cycle->advance($unverified, $next, null);
        assertSameValue(['unverified_reset'], array_column($transition['events'], 'type'), 'Missing or non-prior confirmation must abandon the cycle.');
        assertSameValue(0, $transition['state']['wins_direct'], 'No retrospective win may be fabricated.');
        assertSameValue(0, $transition['state']['losses'], 'No retrospective loss may be fabricated either.');
        assertSameValue(null, $transition['state']['pending'], 'Unverifiable pending decisions are closed.');
    }
});

$test('legacy results and losses remain visible but are excluded from confirmed accuracy', static function (): void {
    $state = [
        'last_processed_round_id' => 'legacy-previous',
        'last_settled_at' => '2026-01-01T00:00:01Z',
        'wins_direct' => 2,
        'wins_g1' => 1,
        'losses' => 2,
        'streak' => 3,
    ];
    $next = fixtureRound('legacy-next', 1, 'red', 'odd', '2026-01-01T00:00:02Z', '2026-01-01T00:00:03Z');
    $result = (new OperationalCycle())->advance($state, $next, null)['state'];
    assertSameValue(2, $result['losses'], 'Previously recorded legacy full losses cannot be discarded.');
    assertSameValue(3, $result['mode_totals']['modo_duplo']['direct_losses'], 'Legacy resolved G1 and RED cycles each imply a direct loss.');
    assertSameValue(2, $result['legacy_totals']['losses'], 'The legacy baseline remains auditable.');
    assertSameValue(0, $result['streak'], 'Unverified historical streaks must not be presented as confirmed streaks.');
    $message = (new TelegramFormatter())->corvoCycleReport($result);
    assertTrue(str_contains($message, 'WINs acumulados no dia: <b>0</b>'), 'Unverified legacy wins are not included in confirmed public totals.');
    assertTrue(str_contains($message, 'REDs acumulados no dia: <b>0</b>'), 'Unverified legacy losses remain in the database, separate from confirmed public totals.');
});

$test('cycle RED report retains pre-reset streak and daily breakdown', static function (): void {
    $state = OperationalCycle::empty();
    $state['wins_direct'] = 2;
    $state['wins_g1'] = 1;
    $state['losses'] = 1;
    $state['resolved_cycles'] = 4;
    $report = (new TelegramFormatter())->corvoCycleReport($state + [
        'red_streak_snapshot' => 3,
    ]);
    assertTrue(str_contains($report, 'WINs consecutivos: <b>3</b>'), 'RED report retains the pre-reset streak.');
    assertTrue(str_contains($report, 'WIN DIRETO') && str_contains($report, 'WIN G1'), 'RED report includes its WIN breakdown.');
    assertTrue(str_contains($report, 'REDs acumulados no dia'), 'RED report includes daily RED total.');
});

$test('backlogged G1 cannot be scored if its retry was acknowledged after the result', static function (): void {
    $cycle = new OperationalCycle();
    $base = fixtureRound('backlog-base', 1, 'red', 'odd', '2026-01-01T00:04:00Z', '2026-01-01T00:04:01Z');
    $miss = fixtureRound('backlog-direct', 1, 'red', 'odd', '2026-01-01T00:04:02Z', '2026-01-01T00:04:03Z');
    $g1 = fixtureRound('backlog-g1', 2, 'black', 'even', '2026-01-01T00:04:04Z', '2026-01-01T00:04:05Z');
    $state = confirmFixtureDecision($cycle->advance(OperationalCycle::empty(), $base, [2, 3])['state'], $base);
    $transition = $cycle->advance($state, $miss, null);
    assertSameValue(1, $transition['state']['mode_totals']['modo_duplo']['direct_losses'], 'The prior confirmed direct loss is preserved.');
    $lateState = confirmFixtureDecision($transition['state'], $g1);
    $result = $cycle->advance($lateState, $g1, null);
    assertSameValue(['unverified_reset'], array_column($result['events'], 'type'), 'A decision reconstructed after G1 is not a live retry.');
    assertSameValue(0, $result['state']['mode_totals']['modo_duplo']['wins_g1'], 'No G1 success is invented during recovery.');
    assertSameValue(1, $result['state']['mode_totals']['modo_duplo']['direct_losses'], 'Earlier losses remain in the audit.');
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
    $projection = $formatter->corvoProjection(17, [2, 3]);
    assertTrue(str_contains($projection, '🔎 <b>PROJEÇÃO DO CORVO</b>'), 'Projection uses the requested title.');
    assertTrue(str_contains($projection, '🚨 <b>NOVA PROJEÇÃO!</b>'), 'Projection uses the requested highlight.');
    assertTrue(str_contains($projection, 'Modo Duplo: <b>2 + 3</b>'), 'Projection prints both double columns.');
    assertTrue(str_contains($projection, 'Referência: <b>17</b>'), 'Projection shows the trigger number instead of its round ID.');
    $direct = $formatter->corvoDirectWin(5, 2, 4);
    $g1 = $formatter->corvoG1Win(5, 2, 4);
    $pending = $formatter->corvoG1Pending(5, 2);
    $red = $formatter->corvoRed(1, 1);
    $report = $formatter->corvoCycleReport([
        'wins_direct' => 2, 'wins_g1' => 1, 'losses' => 1,
        'mode_totals' => ['modo_risco' => ['wins_direct' => 99, 'wins_g1' => 88, 'losses' => 77]],
    ]);
    assertTrue(str_contains($direct, 'WIN DIRETO'), 'Direct-win template is available.');
    assertTrue(str_contains($g1, 'WIN G1') && str_contains($g1, '0 unidades'), 'G1 hit is identified without implying it produced a profit.');
    assertTrue(str_contains($pending, 'G1 PENDENTE'), 'Pending G1 has a dedicated title.');
    assertTrue(str_contains($red, '<b>RED</b>'), 'RED template is available.');
    assertTrue(str_contains($report, 'RELATÓRIO APÓS RED'), 'Cycle report has a dedicated title.');
    assertTrue(str_contains($report, 'WINs acumulados no dia: <b>3</b>'), 'A single public WIN counter combines only double-mode wins.');
    assertTrue(str_contains($report, 'REDs acumulados no dia: <b>1</b>'), 'Only the double-mode RED count is shown.');
    assertTrue(!str_contains($report, '77'), 'Historical risk REDs must never enter the public count.');
    foreach ([$projection, $direct, $g1, $pending, $red, $report] as $message) {
        assertTrue(str_starts_with($message, '<b>🪶 CORVO DA ROLETA | FREE</b>'), 'All operational cards share the same identity.');
        assertSameValue(1, substr_count($message, 'Nada passa despercebido.'), 'Every operational card retains the slogan once.');
        assertTrue(!str_contains($message, 'Simulação experimental'), 'The manually chosen footer remains unchanged.');
        foreach (['Modo Risco', 'modo_risco', 'OOS', 'IC95', 'ROI', 'vantagem não certificada'] as $private) {
            assertTrue(!str_contains(strtolower($message), strtolower($private)), 'Public cards must not expose ' . $private . '.');
        }
    }
    assertSameValue(1, substr_count($direct, 'Acertos teóricos auditados no dia'), 'Direct win has only one public win counter.');
    assertSameValue(1, substr_count($g1, 'Acertos teóricos auditados no dia'), 'G1 has the same single public win counter.');
    assertSameValue(1, substr_count($report, 'WINs acumulados'), 'Report has one public win counter.');
    assertTrue(!str_contains($g1, 'Aguardar 2 rodadas'), 'G1 template must not promise a removed cooldown.');
    assertTrue(str_contains($formatter->corvoAnalyzing(31), 'O CORVO ESTÁ ANALISANDO'), 'Analysis-wait message keeps the CORVO identity.');
    assertTrue(str_contains($formatter->corvoAnalyzing(31), 'Nenhuma hipótese com seleção disponível'), 'Analysis-wait message must not confuse a missing signal with certification.');
    assertTrue(str_contains($formatter->corvoAnalyzing(31), 'ÚLTIMO NÚMERO: <b>31</b>'), 'Analysis-wait message includes the latest observed number.');
    assertTrue(str_contains($formatter->apiUnavailable('roleta', 'stale_source_snapshot'), 'atualizar a fonte: roleta'), 'Source outage copy uses a direct, grammatical source label.');
    assertTrue(!method_exists($formatter, 'observedResult'), 'Generic observed-result Telegram message is removed.');
});

$test('all secondary Telegram templates reject risk publications and hide private metrics', static function (): void {
    $formatter = new TelegramFormatter();
    foreach ([
        static fn () => $formatter->virtualEvaluation('risk_id', 'modo_risco', []),
        static fn () => $formatter->directHit('risk_id', 'MODO RISCO'),
        static fn () => $formatter->g1Hit('risk_id', 'modo_risco', 4),
        static fn () => $formatter->fullLoss('risk_id', 'modo_risco', 4),
        static fn () => $formatter->researchProjection(['strategies' => [
            'first' => ['modes' => ['modo_duplo' => [1, 2]]],
            'second' => ['modes' => ['modo_duplo' => [2, 3]]],
        ]]),
        static fn () => $formatter->researchProjection([
            'selected_mode' => ['mode_id' => 'modo_risco', 'columns' => [1, 2]],
        ]),
    ] as $operation) {
        assertThrows(InvalidArgumentException::class, $operation, 'Ambiguous or risk-mode publications must fail closed.');
    }
    $metrics = ['mode_id' => 'modo_duplo', 'trials' => 10, 'hits' => 6, 'losses' => 4, 'roi' => 0.25];
    foreach ([
        $formatter->virtualEvaluation('secret_strategy_id', 'modo_duplo', $metrics),
        $formatter->directHit('secret_strategy_id', 'modo_duplo'),
        $formatter->g1Hit('secret_strategy_id', 'modo_duplo', 6),
        $formatter->fullLoss('secret_strategy_id', 'modo_duplo', 6),
        $formatter->partialPerformance('hoje', $metrics),
        $formatter->dailyReport('2026-01-01', [
            'counts' => ['wins_direct' => 2, 'wins_g1' => 1, 'losses' => 2, 'inconclusive' => 1],
            'resolved' => 5,
            'hit_rate' => 0.6,
        ]),
    ] as $message) {
        foreach (['modo_risco', 'OOS', 'IC95', 'ROI', 'secret_strategy_id'] as $private) {
            assertTrue(!str_contains(strtolower($message), strtolower($private)), 'Secondary templates must not expose ' . $private . '.');
        }
        assertSameValue(1, substr_count($message, 'Nada passa despercebido.'), 'Virtual templates use the user-specified footer.');
    }
    $daily = $formatter->dailyReport('2026-01-01', [
        'counts' => ['wins_direct' => 2, 'wins_g1' => 1, 'losses' => 2, 'inconclusive' => 1],
        'resolved' => 5,
        'hit_rate' => 0.6,
    ]);
    assertTrue(str_contains($daily, 'WIN DIRETO: 2'), 'Daily report includes the summary direct-win count.');
    assertTrue(str_contains($daily, 'Ciclos resolvidos: 5'), 'Daily report includes resolved count from DailyCycleSummary.');
    assertTrue(str_contains($daily, '60,0%'), 'Daily report includes the calculated hit rate.');
    $pattern = $formatter->patternIdentified('frequencia_minima_gatilho', 'Observação da frequencia_minima_gatilho', 50);
    assertTrue(!str_contains($pattern, 'frequencia_minima_gatilho'), 'Pattern messages cannot leak internal strategy IDs.');
});

$test('operational cycle snapshots use the existing append-only Supabase table', static function (): void {
    $transport = new QueueTransport([
        new HttpResponse(200, '[]'),
        new HttpResponse(201, ''),
        new HttpResponse(201, json_encode([['simulation_id' => hash('sha256', 'corvo-cycle:configured-table:cycle-persisted-round')]], JSON_THROW_ON_ERROR)),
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
    $confirmed = $repository->append($round->roundId, $state, $round->settledAt);
    assertTrue(str_contains($transport->calls[0]['url'], 'corvo_operational_cycle'), 'Latest-state query must filter the cycle snapshots.');
    $payload = json_decode((string) $transport->calls[1]['body'], true, 32, JSON_THROW_ON_ERROR);
    assertSameValue(1, count($payload), 'Cycle snapshot is inserted as one flat PostgREST row.');
    assertSameValue($round->roundId, $payload[0]['metrics']['round_id'], 'Snapshot records the consolidated source round.');
    assertSameValue([2, 3], $payload[0]['metrics']['state']['pending']['double_columns'], 'Snapshot persists the double selection.');
    assertTrue(!isset($payload[0]['metrics']['state']['pending']['risk_columns']), 'Prospective cycle audit has no risk selection.');
    assertSameValue('corvo_cycle_decision', $payload[0]['metrics']['evaluation_type'], 'The prospective decision is written first.');
    assertSameValue(null, $payload[0]['metrics']['state']['pending']['recorded_at'], 'Candidate does not claim acknowledgement before it is written.');
    $checkpoint = json_decode((string) $transport->calls[2]['body'], true, 32, JSON_THROW_ON_ERROR);
    assertSameValue('corvo_operational_cycle', $checkpoint[0]['metrics']['evaluation_type'], 'Checkpoint follows the decision write.');
    assertTrue(is_string($confirmed['pending']['recorded_at']), 'The returned state records an acknowledgement timestamp.');
    assertSameValue($confirmed['pending']['recorded_at'], $checkpoint[0]['metrics']['decision_acknowledged_at'], 'Acknowledgement is durably recorded without backdating.');
});

$test('cycle decisions fail closed on write failure or duplicate checkpoint', static function (): void {
    $base = fixtureRound('cycle-failure', 1, 'red', 'odd', '2026-01-01T00:00:00Z', '2026-01-01T00:00:01Z');
    $state = (new OperationalCycle())->advance(OperationalCycle::empty(), $base, [2, 3])['state'];
    $firstFailure = new QueueTransport([new HttpResponse(500, '')]);
    $repository = new SupabaseCycleStateRepository(
        new RetryingHttpClient($firstFailure, 1, 0), 'https://project.supabase.co', 'sb_secret_test_key', 'configured-table'
    );
    assertThrows(HttpException::class, static fn () => $repository->append($base->roundId, $state, $base->settledAt), 'A failed decision write must not produce a confirmed checkpoint.');
    assertSameValue(1, count($firstFailure->calls), 'A failed first phase cannot write the checkpoint.');
    $conflict = new QueueTransport([new HttpResponse(201, ''), new HttpResponse(201, '[]')]);
    $repository = new SupabaseCycleStateRepository(
        new RetryingHttpClient($conflict, 1, 0), 'https://project.supabase.co', 'sb_secret_test_key', 'configured-table'
    );
    assertThrows(RuntimeException::class, static fn () => $repository->append($base->roundId, $state, $base->settledAt), 'Only the confirmed checkpoint winner may publish.');
    assertSameValue(2, count($conflict->calls), 'Decision must precede the checkpoint claim.');
});

$test('prospective audit records every hypothesis without attributing stale analyses to a new round', static function (): void {
    $rounds = syntheticRounds(array_map(static fn (int $index): int => ($index % 3) + 1, range(0, 59)), 'audit-rankings');
    $base = $rounds[array_key_last($rounds)];
    $analysis = (new StrategyLab(analysisWindowSize: 50))->adaptiveSelection($rounds);
    $state = (new OperationalCycle())->advance(OperationalCycle::empty(), $base, $analysis)['state'];
    $response = new HttpResponse(201, json_encode([
        ['simulation_id' => hash('sha256', 'corvo-cycle:configured-table:' . $base->roundId)],
    ], JSON_THROW_ON_ERROR));
    $transport = new QueueTransport([new HttpResponse(201, ''), $response]);
    $repository = new SupabaseCycleStateRepository(
        new RetryingHttpClient($transport, 1, 0), 'https://project.supabase.co', 'sb_secret_test_key', 'configured-table'
    );
    $repository->append($base->roundId, $state, $base->settledAt);
    $candidate = json_decode((string) $transport->calls[0]['body'], true, 64, JSON_THROW_ON_ERROR)[0]['metrics']['state'];
    assertSameValue(11, count($candidate['hypothesis_decisions']['modo_risco']), 'Every risk hypothesis is recorded before the next result.');
    assertSameValue(11, count($candidate['hypothesis_decisions']['modo_duplo']), 'Every double hypothesis is recorded independently.');
    assertSameValue($base->roundId, $state['last_analysis']['based_on_round_id'], 'Each analysis carries its actual base round.');
    $state['last_analysis']['based_on_round_id'] = 'older-round';
    $transport = new QueueTransport([new HttpResponse(201, ''), $response]);
    $repository = new SupabaseCycleStateRepository(
        new RetryingHttpClient($transport, 1, 0), 'https://project.supabase.co', 'sb_secret_test_key', 'configured-table'
    );
    $repository->append($base->roundId, $state, $base->settledAt);
    $candidate = json_decode((string) $transport->calls[0]['body'], true, 64, JSON_THROW_ON_ERROR)[0]['metrics']['state'];
    assertSameValue([], $candidate['hypothesis_decisions'], 'An older ranking must not be recorded as a new decision.');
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

$test('minimum-frequency trigger excludes the unique least frequent column and separates zero', static function (): void {
    $lab = new StrategyLab(analysisWindowSize: 50);
    $numbers = [...array_fill(0, 20, 1), ...array_fill(0, 16, 2), ...array_fill(0, 11, 3), 0, 0, 3];
    $rounds = syntheticRounds($numbers, 'minimum-trigger');
    $selections = $lab->nextSelections($rounds);
    assertSameValue([1, 2], $selections['frequencia_minima_gatilho']['ranked_columns'], 'The unique least frequent column 3 is the trigger, not a selected column.');
    assertSameValue([1, 2], (new StrategyLab(analysisWindowSize: 20))->nextSelections($rounds)['frequencia_minima_gatilho']['ranked_columns'], 'This hypothesis always uses its explicit 50-round window.');
    assertSameValue(null, $lab->nextSelections(array_slice($rounds, 0, 49))['frequencia_minima_gatilho']['ranked_columns'], 'A complete 50-round window is required.');
    $notTriggered = syntheticRounds([...$numbers, 1], 'minimum-inactive');
    assertSameValue(null, $lab->nextSelections($notTriggered)['frequencia_minima_gatilho']['ranked_columns'], 'The minimum column must be the latest result.');
    $tie = syntheticRounds([...array_fill(0, 18, 1), ...array_fill(0, 15, 2), ...array_fill(0, 16, 3), 2], 'minimum-tie');
    assertSameValue(null, $lab->nextSelections($tie)['frequencia_minima_gatilho']['ranked_columns'], 'A tie for minimum is inconclusive.');
    $afterZero = syntheticRounds([...array_fill(0, 19, 1), ...array_fill(0, 17, 2), ...array_fill(0, 13, 3), 0], 'minimum-zero');
    $zeroSelections = $lab->nextSelections($afterZero);
    assertSameValue(null, $zeroSelections['frequencia_minima_gatilho']['ranked_columns'], 'Zero cannot be a minimum-column trigger.');
    assertSameValue([2, 3, 1], $zeroSelections['distribuicao_apos_zero']['ranked_columns'], 'The separate post-zero hypothesis still triggers.');
    $adaptive = $lab->adaptiveSelection($rounds);
    assertSameValue(2, $adaptive['window_distribution']['zero'], 'Zero remains a separate count in the adaptive window.');
    assertSameValue(11, count($adaptive['rankings']['modo_risco']), 'An inactive trigger never suppresses other hypotheses.');
});

$test('adaptive ranking reprocesses every mode and independently applies the OOS gate', static function (): void {
    $rounds = syntheticRounds(array_map(static fn (int $index): int => ($index % 2) + 1, range(0, 409)), 'adaptive-gate');
    $adaptive = (new StrategyLab(analysisWindowSize: 50))->adaptiveSelection($rounds);
    assertSameValue('experimental_virtual', $adaptive['mode'], 'A ranking is experimental rather than a probability.');
    assertSameValue(11, count($adaptive['rankings']['modo_risco']), 'Risk evaluates all hypotheses.');
    assertSameValue(11, count($adaptive['rankings']['modo_duplo']), 'Double evaluates all hypotheses.');
    $byMode = [];
    foreach ($adaptive['rankings'] as $mode => $candidates) {
        foreach ($candidates as $candidate) {
            $byMode[$mode][$candidate['strategy_id']] = $candidate;
        }
    }
    $risk = $byMode['modo_risco']['permanencia_coluna'];
    $double = $byMode['modo_duplo']['permanencia_coluna'];
    assertSameValue(false, $risk['statistical_gate']['passed'], 'The deliberately losing risk mode fails independently.');
    assertSameValue(true, $double['statistical_gate']['passed'], 'The deliberately winning double mode can pass the exploratory filter by itself.');
    assertSameValue(false, $double['statistical_gate']['advantage_certified'], 'An exploratory repeated gate is not a certification of an advantage.');
    assertTrue($risk['historical']['direct']['losses'] > 0, 'Historical losses are retained.');
    assertSameValue(50, $risk['recent']['rounds'], 'Recent comparison spans the last 50 observed outcomes.');
    assertTrue(array_key_exists('max_drawdown_units', $risk['recent']['direct']), 'Recent drawdown is compared.');
    assertTrue(array_key_exists('roi_ci95_approx', $risk['recent']['g1']), 'Recent G1 ROI uncertainty is exposed.');
    assertTrue($risk['statistical_gate']['trials'] >= 200, 'Each mode retains the 200 OOS trial minimum.');
});

$test('adaptive ranking refreshes its decisions on the next observation', static function (): void {
    $lab = new StrategyLab(analysisWindowSize: 50);
    $numbers = [...array_fill(0, 25, 1), ...array_fill(0, 25, 2)];
    $first = $lab->adaptiveSelection(syntheticRounds($numbers, 'refresh-a'));
    $second = $lab->adaptiveSelection(syntheticRounds([...$numbers, 1], 'refresh-b'));
    $lookup = static function (array $rankings): array {
        foreach ($rankings['modo_risco'] as $candidate) {
            if ($candidate['strategy_id'] === 'frequencia_janela') {
                return $candidate['columns'];
            }
        }
        throw new RuntimeException('Frequency candidate missing.');
    };
    assertSameValue([2], $lookup($first['rankings']), 'The most recent column resolves the original frequency tie.');
    assertSameValue([1], $lookup($second['rankings']), 'The next observation must cause the hypothesis to be recomputed.');
});

$test('operational cycle uses only the adaptive double selection and preserves past risk totals', static function (): void {
    $cycle = new OperationalCycle();
    $base = syntheticRounds([1], 'separate-selection')[0];
    $selection = ['modes' => [
        'modo_risco' => ['strategy_id' => 'risk_hypothesis', 'columns' => [3]],
        'modo_duplo' => ['strategy_id' => 'double_hypothesis', 'columns' => [1, 2]],
    ]];
    $state = $cycle->advance(OperationalCycle::empty(), $base, $selection)['state'];
    assertSameValue([1, 2], $state['pending']['double_columns'], 'Double keeps its own selection.');
    assertSameValue(['modo_duplo'], array_keys($state['pending']['modes']), 'Only the double mode opens an operational cycle.');
    assertSameValue('double_hypothesis', $state['pending']['modes']['modo_duplo']['strategy_id'], 'Double hypothesis is auditable.');
    // Simulate a pending state and risk counters persisted by the earlier two-mode release.
    $state['pending']['risk_columns'] = [3];
    $state['pending']['modes']['modo_risco'] = [
        'strategy_id' => 'old_risk', 'columns' => [3], 'stage' => 'awaiting_direct',
    ];
    $riskTotals = [
        'wins_direct' => 7, 'wins_g1' => 6, 'direct_losses' => 8,
        'losses' => 5, 'streak' => 2, 'stake_units' => 42, 'net_units' => -9,
        'financial_totals_scope' => 'all_recorded',
    ];
    $state['mode_totals']['modo_risco'] = $riskTotals;
    $state = confirmFixtureDecision($state, $base);
    $next = syntheticRounds([1, 3, 3], 'separate-selection');
    $direct = $cycle->advance($state, $next[1], $selection);
    assertSameValue(['risk_cycle_retired', 'g1_pending'], array_column($direct['events'], 'type'), 'Old risk work is retired without publishing a risk result.');
    assertSameValue($riskTotals, $direct['state']['mode_totals']['modo_risco'], 'Earlier risk totals are preserved byte-for-byte.');
    assertSameValue(1, $direct['state']['mode_totals']['modo_duplo']['direct_losses'], 'Double direct loss is counted once.');
    assertSameValue(-2, $direct['state']['mode_totals']['modo_duplo']['net_units'], 'Double return includes both losing stakes.');
    assertSameValue(['modo_duplo'], array_keys($direct['state']['pending']['modes']), 'The prior risk cycle no longer blocks the double G1.');
    $state = confirmFixtureDecision($direct['state'], $next[1]);
    $resolved = $cycle->advance($state, $next[2], $selection);
    assertSameValue(['red', 'cycle_report', 'projection'], array_column($resolved['events'], 'type'), 'A double G1 loss produces exactly one RED and report.');
    assertSameValue(1, $resolved['state']['mode_totals']['modo_duplo']['losses'], 'Double full loss is recorded independently after G1.');
    assertSameValue(-6, $resolved['state']['mode_totals']['modo_duplo']['net_units'], 'Both direct and doubled G1 losses are retained.');
    assertSameValue($riskTotals, $resolved['state']['mode_totals']['modo_risco'], 'Neither risk wins nor risk REDs are changed.');
});

$test('previously resolved double cycle does not count an old pending risk G1', static function (): void {
    $cycle = new OperationalCycle();
    $rounds = syntheticRounds([1, 3], 'retired-risk-only');
    $state = $cycle->advance(OperationalCycle::empty(), $rounds[0], [1, 2])['state'];
    $state['pending']['modes']['modo_duplo']['stage'] = 'resolved';
    $state['pending']['modes']['modo_risco'] = ['strategy_id' => 'old_risk', 'columns' => [3], 'stage' => 'awaiting_g1'];
    $state['pending']['risk_columns'] = [3];
    $state['pending']['stage'] = 'awaiting_g1';
    $state['mode_totals']['modo_duplo']['wins_direct'] = 1;
    $state['wins_direct'] = 1;
    $riskTotals = ['wins_direct' => 3, 'wins_g1' => 2, 'losses' => 4, 'net_units' => -7];
    $state['mode_totals']['modo_risco'] = $riskTotals;
    $state = confirmFixtureDecision($state, $rounds[0]);
    $transition = $cycle->advance($state, $rounds[1], [1, 2]);
    assertSameValue(['risk_cycle_retired', 'projection'], array_column($transition['events'], 'type'), 'Prior risk retry is retired instead of being published as a result.');
    assertSameValue(1, $transition['state']['wins_direct'], 'The resolved double win is not counted again.');
    assertSameValue(0, $transition['state']['losses'], 'Old risk results cannot create a double RED.');
    assertSameValue($riskTotals, $transition['state']['mode_totals']['modo_risco'], 'Historical risk counters remain untouched.');
    assertSameValue(['modo_duplo'], array_keys($transition['state']['pending']['modes']), 'A new single double cycle can start.');
});

$test('adaptive engine handles a 5000-round synthetic history within a bounded memory footprint', static function (): void {
    $rounds = syntheticRounds(array_map(static fn (int $index): int => $index % 37, range(0, 4999)), 'adaptive-volume');
    $start = hrtime(true);
    $result = (new StrategyLab(analysisWindowSize: 50))->adaptiveSelection($rounds);
    $seconds = (hrtime(true) - $start) / 1_000_000_000;
    assertSameValue(5000, $result['history_rounds'], 'The entire configured historical limit is evaluated.');
    assertSameValue(11, count($result['rankings']['modo_duplo']), 'Full-volume ranking retains all candidates.');
    assertTrue(memory_get_peak_usage(true) < 512 * 1024 * 1024, 'One-candidate-at-a-time processing must stay below 512 MiB in this fixture.');
    $state = (new OperationalCycle())->advance(OperationalCycle::empty(), $rounds[array_key_last($rounds)], $result)['state'];
    $snapshotBytes = strlen(json_encode($state, JSON_THROW_ON_ERROR));
    assertTrue($snapshotBytes < 150_000, 'A cycle checkpoint should not retain full per-round backtest records.');
    echo sprintf("INFO adaptive 5000 synthetic rounds: %.2fs, peak %.1f MiB, checkpoint %.1f KiB\n",
        $seconds, memory_get_peak_usage(true) / 1048576, $snapshotBytes / 1024);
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
    assertSameValue(22, count($results), 'Eleven hypotheses should each receive separate risk and double evaluations.');
    assertSameValue(11, count(array_unique(array_column($results, 'strategy_id'))), 'Hypothesis metrics must not be pooled.');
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
    assertSameValue(11, count($research['next_round_projection']['strategies']), 'Each registered hypothesis must receive an independently computed projection.');
    assertSameValue('experimental', $research['next_round_projection']['classification'], 'Research projections must be explicitly experimental.');
    assertSameValue(false, $research['next_round_projection']['operational_decision'], 'Retrospective research previews are not prospective operational entries.');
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

$test('collector resumes from persisted checkpoint after a source outage and missing history', static function (): void {
    $first = fixtureEvent('recovery-first', 19, 'Red', 'Odd', '2026-01-01T00:00:00Z', '2026-01-01T00:00:50Z');
    $latest = fixtureEvent('recovery-latest', 2, 'Black', 'Even', '2026-01-01T00:09:00Z', '2026-01-01T00:09:50Z');
    $transport = new QueueTransport([
        new HttpResponse(200, json_encode([$first], JSON_THROW_ON_ERROR)),
        new HttpResponse(503, ''),
        new HttpResponse(200, json_encode([$latest], JSON_THROW_ON_ERROR)),
        new HttpResponse(200, json_encode([$latest], JSON_THROW_ON_ERROR)),
    ]);
    $source = new EvolutionRoundsClient(new RetryingHttpClient($transport, 1, 0), 'https://source.example/rounds', new RoundParser('configured-table'));
    $repository = new MemoryRoundRepository();
    $collector = new RoundCollector($source, $repository, 'configured-table', 180, 90,
        static fn (): DateTimeImmutable => new DateTimeImmutable('2026-01-01T00:10:00Z'));

    $collector->collectOnce();
    assertThrows(HttpException::class, static fn () => $collector->collectOnce(), 'The outage must not create a round.');
    $recovered = $collector->collectOnce();
    assertSameValue(false, $recovered->stale, 'Recent source data should be available after recovery.');
    assertSameValue(false, $recovered->sourceBehindCheckpoint, 'A newer source must advance the persisted checkpoint.');
    assertSameValue(['recovery-latest'], array_map(static fn (Round $round): string => $round->roundId, $recovered->newRounds), 'Missing history must not prevent collection.');
    assertSameValue(2, count($repository->rows), 'Previously stored rounds must be preserved.');
    assertSameValue([], $collector->collectOnce()->newRounds, 'A repeated snapshot must not duplicate processing.');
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


$test('V314 delivery audit verifies timely publication', static function (): void {
    $audit = \RouletteEngine\Roulette\Statistics\PublicDeliveryAudit::class;

    $base = new DateTimeImmutable('2026-12-10T15:00:00Z');
    $start = new DateTimeImmutable('2026-12-10T15:00:30Z');
    $end = new DateTimeImmutable('2026-12-10T15:01:00Z');

    $receipt = [
        'status' => 'SENT',
        'message_id' => 1001,
        'acknowledged_at' => '2026-12-10T15:00:10.000000Z',
    ];

    $result = $audit::classify(
        'direct', $receipt, $start,
        null, null, $base, $end
    );

    assertSameValue(
        'VERIFIED', $result['status'],
        'Timely publication must be verified.'
    );

    $result = $audit::classify(
        'direct', null, $start,
        null, null, $base, $end
    );

    assertSameValue(
        'UNVERIFIED', $result['status'],
        'Missing receipt must never count as verified.'
    );

    $receipt['acknowledged_at'] = '2026-12-10T15:00:30.000000Z';

    $result = $audit::classify(
        'direct', $receipt, $start,
        null, null, $base, $end
    );

    assertSameValue(
        'INCONCLUSIVE', $result['status'],
        'Late publication must not be verified.'
    );
});

$test('V314 delivery audit rejects cancelled and unknown deliveries', static function (): void {
    $audit = \RouletteEngine\Roulette\Statistics\PublicDeliveryAudit::class;

    foreach (['CANCELLED', 'UNKNOWN', 'FAILED'] as $status) {
        $result = $audit::classify(
            'direct',
            [
                'status' => $status,
                'message_id' => null,
                'acknowledged_at' => null,
            ],
            new DateTimeImmutable('2026-12-10T15:00:30Z')
        );

        assertSameValue(
            'UNVERIFIED', $result['status'],
            'Unconfirmed delivery cannot be verified.'
        );
    }
});

$test('V314 delivery audit treats wins and losses consistently', static function (): void {
    $audit = \RouletteEngine\Roulette\Statistics\PublicDeliveryAudit::class;

    $base = new DateTimeImmutable('2026-12-10T15:00:00Z');
    $start = new DateTimeImmutable('2026-12-10T15:00:30Z');
    $end = new DateTimeImmutable('2026-12-10T15:01:00Z');
    $retryStart = new DateTimeImmutable('2026-12-10T15:01:30Z');

    $projection = [
        'status' => 'SENT',
        'message_id' => 1001,
        'acknowledged_at' => '2026-12-10T15:00:10.000000Z',
    ];

    $retry = [
        'status' => 'SENT',
        'message_id' => 1002,
        'acknowledged_at' => '2026-12-10T15:01:10.000000Z',
    ];

    foreach (['g1', 'red'] as $type) {
        $result = $audit::classify(
            $type, $projection, $start,
            $retry, $retryStart, $base, $end
        );

        assertSameValue(
            'VERIFIED', $result['status'],
            'Same verification rules for hits and losses.'
        );

        $result = $audit::classify(
            $type, $projection, $start,
            null, $retryStart, $base, $end
        );

        assertSameValue(
            'INCONCLUSIVE', $result['status'],
            'Missing intermediate receipt must be identified.'
        );
    }

    $retry['acknowledged_at'] = '2026-12-10T15:00:50.000000Z';

    $result = $audit::classify(
        'red', $projection, $start,
        $retry, $retryStart, $base, $end
    );

    assertSameValue(
        'INCONCLUSIVE', $result['status'],
        'Intermediate publication cannot precede first settlement.'
    );
});

$test('V314 delivery audit summary preserves all loss categories', static function (): void {
    $checkpoints = [];

    $fixtures = [
        ['direct', 'VERIFIED'],
        ['g1', 'VERIFIED'],
        ['red', 'VERIFIED'],
        ['red', 'UNVERIFIED'],
        ['red', 'INCONCLUSIVE'],
        ['direct', 'UNVERIFIED'],
    ];

    foreach ($fixtures as $index => [$type, $status]) {
        $checkpoints[] = [
            'last_processed_round_id' => 'audit-' . $index,
            'last_settled_at' => sprintf(
                '2026-12-10T15:%02d:00Z', $index
            ),
            'pending' => null,
            'last_events' => [[
                'type' => $type,
                'mode_id' => 'modo_duplo',
                'public_audit' => [
                    'version' => 1,
                    'status' => $status,
                ],
            ]],
        ];
    }

    $summary = (
        new \RouletteEngine\Roulette\Statistics\PublicDeliverySummary()
    )->summarize('2026-12-10', $checkpoints);

    assertSameValue(3, $summary['resolved'], 'Verified total.');
    assertSameValue(1, $summary['counts']['wins_direct'], 'Direct.');
    assertSameValue(1, $summary['counts']['wins_g1'], 'G1.');
    assertSameValue(1, $summary['counts']['losses'], 'Verified loss.');

    assertSameValue(
        1, $summary['groups']['UNVERIFIED']['losses'],
        'Unverified losses must be preserved.'
    );

    assertSameValue(
        1, $summary['groups']['INCONCLUSIVE']['losses'],
        'Inconclusive losses must be preserved.'
    );
});


$test('V314 ledger receipt persistence and idempotency', static function (): void {
    $key = 'cycle:projection:audit-round';

    $id = hash(
        'sha256',
        'delivery-outcome:v1:' . json_encode(
            ['configured-table', $key],
            JSON_THROW_ON_ERROR
        )
    );

    $receipt = [
        'status' => 'SENT',
        'message_id' => 1001,
        'acknowledged_at' => '2026-12-10T15:00:10.000000Z',
    ];

    $stored = json_encode([[
        'metrics' => [
            'evaluation_type' => 'delivery_outcome',
            'event_key' => $key,
            'receipt' => $receipt,
        ],
    ]], JSON_THROW_ON_ERROR);

    $transport = new QueueTransport([
        new HttpResponse(201, json_encode([
            ['simulation_id' => $id],
        ], JSON_THROW_ON_ERROR)),
        new HttpResponse(200, $stored),
        new HttpResponse(201, '[]'),
        new HttpResponse(200, $stored),
        new HttpResponse(201, '[]'),
        new HttpResponse(200, $stored),
        new HttpResponse(200, '[]'),
    ]);

    $ledger = new SupabaseDeliveryLedger(
        new RetryingHttpClient($transport, 1, 0),
        'https://project.supabase.co',
        'sb_secret_test_key',
        'configured-table'
    );

    $ledger->recordOutcome($key, $receipt);

    assertSameValue(
        $receipt, $ledger->outcome($key),
        'Receipt must be recoverable.'
    );

    $ledger->recordOutcome($key, $receipt);

    $conflicting = $receipt;
    $conflicting['message_id'] = 9999;

    assertThrows(
        RuntimeException::class,
        static fn () => $ledger->recordOutcome($key, $conflicting),
        'Conflicting receipt must be rejected.'
    );

    assertSameValue(
        null, $ledger->outcome('missing-event'),
        'Missing receipt must remain unconfirmed.'
    );

    $body = json_decode(
        $transport->calls[0]['body'],
        true, 32, JSON_THROW_ON_ERROR
    );

    assertSameValue(
        $id, $body[0]['simulation_id'],
        'Receipt identity must be deterministic.'
    );

    assertSameValue(
        'delivery_outcome',
        $body[0]['metrics']['evaluation_type'],
        'Receipt must remain separate from claim.'
    );
});

$test('V314 ledger rejects invalid delivery confirmations', static function (): void {
    $transport = new QueueTransport([]);

    $ledger = new SupabaseDeliveryLedger(
        new RetryingHttpClient($transport, 1, 0),
        'https://project.supabase.co',
        'sb_secret_test_key',
        'configured-table'
    );

    $invalid = [
        [
            'status' => 'SENT',
            'message_id' => null,
            'acknowledged_at' => null,
        ],
        [
            'status' => 'SENT',
            'message_id' => 1001,
            'acknowledged_at' => 'invalid-date',
        ],
        [
            'status' => 'UNKNOWN',
            'message_id' => 1001,
            'acknowledged_at' => null,
        ],
    ];

    foreach ($invalid as $receipt) {
        assertThrows(
            InvalidArgumentException::class,
            static fn () => $ledger->recordOutcome(
                'invalid-receipt', $receipt
            ),
            'Invalid receipt must not be persisted.'
        );
    }

    assertSameValue(
        0, count($transport->calls),
        'Invalid receipts must not reach Supabase.'
    );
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
    $simulationResponses = array_fill(0, 22, new HttpResponse(201, ''));
    $simulationTransport = new QueueTransport($simulationResponses);
    $service = new ColumnResearchService(
        new SupabaseRoundRepository(new RetryingHttpClient($roundTransport, 1, 0), 'https://project.supabase.co', 'sb_secret_test_key'),
        new SupabaseSimulationRepository(new RetryingHttpClient($simulationTransport, 1, 0), 'https://project.supabase.co', 'sb_secret_test_key')
    );
    $evaluations = $service->evaluateStrategies('configured-table', 30, 100, 5, 12);
    assertSameValue(22, count($evaluations), 'Each hypothesis/mode pair must be returned independently.');
    assertSameValue(22, count($simulationTransport->calls), 'Every separate evaluation must be persisted.');
    $first = json_decode((string) $simulationTransport->calls[0]['body'], true, 512, JSON_THROW_ON_ERROR)[0];
    assertSameValue('virtual_only', $first['mode'], 'Persisted run must be virtual-only.');
    assertSameValue('strategy_lab_walk_forward', $first['metrics']['evaluation_type'], 'Persisted metrics must identify walk-forward research.');
    assertTrue(isset($first['metrics']['historical_analysis']), 'Persisted run must include the descriptive column analysis.');
    assertTrue(isset($first['metrics']['latest_observed_round_id']), 'Persisted run must identify its latest observed input.');
});

$test('protected dashboard exposes adaptive double metrics and preserves risk history separately', static function (): void {
    $rounds = syntheticRounds(array_map(static fn (int $index): int => ($index % 3) + 1, range(0, 79)), 'admin-adaptive');
    $analysis = (new StrategyLab(analysisWindowSize: 50))->adaptiveSelection($rounds);
    $state = (new OperationalCycle())->advance(OperationalCycle::empty(), $rounds[array_key_last($rounds)], $analysis)['state'];
    $state['mode_totals']['modo_risco'] = ['wins_direct' => 9, 'wins_g1' => 4, 'losses' => 7];
    $otherState = $state;
    $otherState['last_analysis']['based_on_round_id'] = 'different-table';
    $rows = [
        [
            'simulation_id' => 'other-table-snapshot', 'table_id' => 'other-table',
            'created_at' => '2026-01-01T03:00:00Z', 'mode' => 'virtual_only',
            'metrics' => ['evaluation_type' => 'corvo_operational_cycle', 'state' => $otherState],
        ],
        [
            'simulation_id' => 'admin-adaptive-snapshot', 'table_id' => 'configured-table',
            'created_at' => '2026-01-01T02:00:00Z', 'mode' => 'virtual_only',
            'metrics' => ['evaluation_type' => 'corvo_operational_cycle', 'state' => $state],
        ],
    ];
    $transport = new QueueTransport([new HttpResponse(200, json_encode($rows, JSON_THROW_ON_ERROR))]);
    $repository = new SupabaseSimulationRepository(
        new RetryingHttpClient($transport, 1, 0), 'https://project.supabase.co', 'sb_secret_test_key'
    );
    $controller = new AdminDashboardController(str_repeat('a', 40), null, $repository, null, 'configured-table');
    ob_start();
    @$controller->show('Bearer unauthorized');
    $unauthorized = json_decode((string) ob_get_clean(), true, 512, JSON_THROW_ON_ERROR);
    assertSameValue('unauthorized', $unauthorized['status'], 'Adaptive metrics are protected by the existing Bearer gate.');
    assertSameValue(0, count($transport->calls), 'Unauthorized requests never fetch simulation history.');
    ob_start();
    @$controller->show('Bearer ' . str_repeat('a', 40));
    $payload = json_decode((string) ob_get_clean(), true, 512, JSON_THROW_ON_ERROR);
    $adaptive = $payload['research']['adaptive_engine'];
    assertSameValue(true, $payload['daily_close']['implemented'], 'Dashboard should expose the integrated daily close feature.');
    assertSameValue(null, $payload['daily_close']['last_close'], 'Missing persisted closure is not invented.');
    assertSameValue(null, $payload['daily_close']['delivery_status'], 'Missing delivery state is not invented.');
    assertTrue(is_string($payload['daily_close']['next_scheduled_at']), 'Dashboard exposes the calculated next local midnight.');
    assertSameValue(false, $payload['continuity']['verified'], 'Dashboard does not claim source sequence continuity.');
    assertSameValue($rounds[array_key_last($rounds)]->roundId, $adaptive['based_on_round_id'], 'Dashboard selects the configured table and identifies the base round.');
    assertSameValue(50, $adaptive['analysis_window'], 'The protected dashboard reports the current analysis window.');
    assertTrue(is_string($adaptive['modo_duplo']['selection']['strategy_id']), 'Selected double strategy ID remains available privately.');
    assertTrue(array_key_exists('trials', $adaptive['modo_duplo']['selection']['statistical_gate']), 'OOS trial count remains available privately.');
    assertTrue(array_key_exists('adjusted_hit_rate_interval', $adaptive['modo_duplo']['selection']['statistical_gate']), 'Adjusted interval remains available privately.');
    assertTrue(array_key_exists('roi', $adaptive['modo_duplo']['selection']['historical']['direct']), 'Historical virtual ROI remains available privately.');
    assertSameValue(11, count($adaptive['modo_duplo']['ranking']), 'Private adaptive ranking retains all double hypotheses.');
    assertSameValue(7, $adaptive['historical_risk']['operational_totals']['losses'], 'Historical risk losses remain separately available.');
    assertSameValue(0, $adaptive['modo_duplo']['operational_totals']['losses'], 'Historical risk losses are not mixed into double totals.');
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
    assertSameValue(false, $payload['continuity']['verified'], 'The dashboard must not claim that snapshot adjacency proves source continuity.');
    assertSameValue(null, $payload['analysis']['window'], 'No current analysis should be computed from stale source data.');
    assertSameValue(1, count($roundTransport->calls), 'Stale dashboard request must not load the analysis history.');
    assertSameValue(true, $payload['research']['projection_enabled'], 'Dashboard must indicate research projection support.');
    assertSameValue(null, $payload['research']['next_round_projection'], 'Dashboard must suspend projection generation on stale source data.');
});

$test('admin dashboard suspends when fresh source differs from persisted history', static function (): void {
    $now = gmdate('Y-m-d\TH:i:s\Z');
    $row = ['round_id' => 'stored-round', 'table_id' => 'configured-table', 'number' => 1,
        'color' => 'red', 'parity' => 'odd', 'started_at' => $now, 'settled_at' => $now];
    $roundTransport = new QueueTransport([
        new HttpResponse(200, json_encode([['settled_at' => $now]], JSON_THROW_ON_ERROR)),
        new HttpResponse(200, json_encode([$row], JSON_THROW_ON_ERROR)),
    ]);
    $roundRepository = new SupabaseRoundRepository(new RetryingHttpClient($roundTransport, 1, 0), 'https://project.supabase.co', 'sb_secret_test_key');
    $simulationRepository = new SupabaseSimulationRepository(new RetryingHttpClient(new QueueTransport([new HttpResponse(200, '[]')]), 1, 0), 'https://project.supabase.co', 'sb_secret_test_key');
    $controller = new AdminDashboardController(
        str_repeat('a', 40), $roundRepository, $simulationRepository,
        new ArrayRoundsSource([fixtureRound('source-round', 1, 'red', 'odd', $now, $now)]),
        'configured-table'
    );
    ob_start();
    @$controller->show('Bearer ' . str_repeat('a', 40));
    $payload = json_decode((string) ob_get_clean(), true, 512, JSON_THROW_ON_ERROR);
    assertSameValue(true, $payload['source']['fresh'], 'Source is fresh in this scenario.');
    assertSameValue(true, $payload['analysis']['suspended'], 'Different source and stored rounds must suspend analysis.');
    assertSameValue(null, $payload['research']['next_round_projection'], 'Out-of-sync data must not produce a projection.');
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
$serverEnv = getenv();
$serverEnv['ADMIN_DASHBOARD_TOKEN'] = 'fixture-admin-token-0123456789-abcdef';
$serverEnv['HEALTH_TEST_SECRET'] = 'fixture-secret-must-not-be-exposed';
$process = proc_open($command, [
    0 => ['pipe', 'r'],
    1 => ['pipe', 'w'],
    2 => ['pipe', 'w'],
], $pipes, null, $serverEnv);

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
    assertTrue(str_contains($http_response_header[0] ?? '', '200'), 'GET /health must return HTTP 200 without authentication.');
    assertTrue(!str_contains((string) $health, $serverEnv['ADMIN_DASHBOARD_TOKEN']), 'Health body must not expose credentials.');

    $socket = stream_socket_client("tcp://127.0.0.1:{$port}", $errno, $error, 5);
    assertTrue(is_resource($socket), 'HEAD /health must accept an HTTP connection.');
    try {
        stream_set_timeout($socket, 5);
        fwrite($socket, "HEAD /health?probe=uptimerobot HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n");
        $rawHead = stream_get_contents($socket);
        $socketState = stream_get_meta_data($socket);
    } finally {
        fclose($socket);
    }
    assertSameValue(false, $socketState['timed_out'], 'HEAD /health must complete promptly.');
    assertTrue(is_string($rawHead) && str_contains($rawHead, "\r\n\r\n"), 'HEAD /health must return HTTP headers.');
    [$headHeaders, $headBody] = explode("\r\n\r\n", $rawHead, 2);
    assertTrue(preg_match('/\AHTTP\/1\.[01] 200\b/', $headHeaders) === 1, 'HEAD /health must return HTTP 200 without authentication.');
    assertTrue(stripos($headHeaders, 'Content-Type: application/json; charset=utf-8') !== false, 'HEAD /health keeps the GET content type.');
    assertTrue(stripos($headHeaders, 'Cache-Control: no-store') !== false, 'HEAD /health keeps the GET cache policy.');
    assertSameValue('', $headBody, 'HEAD /health must not send any body bytes.');
    assertTrue(!str_contains($headHeaders, $serverEnv['ADMIN_DASHBOARD_TOKEN'])
        && !str_contains($headHeaders, $serverEnv['HEALTH_TEST_SECRET']), 'Health headers must not expose credentials.');
    $passed++;
    echo "PASS public GET and bodyless HEAD health checks\n";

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
    $headContext = stream_context_create(['http' => ['method' => 'HEAD', 'ignore_errors' => true]]);
    $headStatus = file_get_contents($baseUrl . '/status', false, $headContext);
    assertSameValue('', $headStatus, 'Disallowed HEAD routes must not return a response body.');
    assertTrue(str_contains($http_response_header[0] ?? '', '405'), 'HEAD is enabled only for /health.');
    $postContext = stream_context_create([
        'http' => [
            'method' => 'POST',
            'ignore_errors' => true,
            'header' => "Content-Type: application/json\r\n",
            'content' => '{}',
        ],
    ]);
    $postHealth = file_get_contents($baseUrl . '/health', false, $postContext);
    assertTrue(is_string($postHealth), 'POST /health should return an error payload.');
    assertTrue(str_contains($http_response_header[0] ?? '', '405'), 'POST /health must remain disallowed.');
    assertTrue(in_array('Allow: GET, HEAD', $http_response_header, true), 'Health method response must advertise GET and HEAD.');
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
