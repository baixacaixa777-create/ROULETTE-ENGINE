<?php

declare(strict_types=1);

use RouletteEngine\Collector\RoundCollector;
use RouletteEngine\Infrastructure\Http\HttpException;
use RouletteEngine\Infrastructure\Http\HttpResponse;
use RouletteEngine\Infrastructure\Http\HttpTransport;
use RouletteEngine\Infrastructure\Http\HttpTransportException;
use RouletteEngine\Infrastructure\Http\RetryingHttpClient;
use RouletteEngine\Persistence\RoundRepository;
use RouletteEngine\Persistence\SupabaseRoundRepository;
use RouletteEngine\Roulette\Domain\InvalidRoundDataException;
use RouletteEngine\Roulette\Domain\Round;
use RouletteEngine\Roulette\Domain\RoundParser;
use RouletteEngine\Roulette\Source\EvolutionRoundsClient;
use RouletteEngine\Roulette\Source\RoundsSource;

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
    assertSameValue('black', $rounds[0]->color, 'Color should be deterministically derived from the number.');
    assertSameValue('even', $rounds[0]->parity, 'Parity should be deterministically derived from the number.');
});

$test('zero derives green and zero labels when source labels are omitted', static function () use ($parser): void {
    $event = fixtureEvent('fixture-zero-derived', 0, 'Green', 'Zero', '2026-01-01T00:00:00Z', '2026-01-01T00:00:50Z');
    unset($event['data']['result']['outcome']['color'], $event['data']['result']['outcome']['type']);

    $rounds = $parser->parseRecords([$event]);

    assertSameValue('green', $rounds[0]->color, 'Zero should derive as green.');
    assertSameValue('zero', $rounds[0]->parity, 'Zero should derive as zero parity.');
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

    (new RoundCollector(new ArrayRoundsSource([$first]), $repository, $first->tableId, 180, 90, $clock))->collectOnce();
    (new RoundCollector(new ArrayRoundsSource([$first, $second]), $repository, $first->tableId, 180, 90, $clock))->collectOnce();
    (new RoundCollector(new ArrayRoundsSource([$first, $second]), $repository, $first->tableId, 180, 90, $clock))->collectOnce();

    assertSameValue(2, count($repository->rows), 'Reconstructed collectors should rely on repository IDs for recovery.');
    assertSameValue($second->settledAt, $repository->latestSettledAt($first->tableId), 'Checkpoint should be the latest settled round.');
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
        'Only approved round fields should be sent to Supabase.'
    );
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

$test('migration declares uniqueness, integrity constraints, and indexes', static function (): void {
    $migration = file_get_contents(dirname(__DIR__) . '/supabase/migrations/202612060001_create_roulette_rounds.sql');
    assertTrue(is_string($migration), 'Migration must be readable.');
    assertTrue(str_contains($migration, 'round_id text PRIMARY KEY'), 'Round ID must be unique.');
    assertTrue(str_contains($migration, 'number BETWEEN 0 AND 36'), 'Number range must be constrained.');
    assertTrue(str_contains($migration, 'roulette_rounds_table_settled_idx'), 'Chronological lookup index must exist.');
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
