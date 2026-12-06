<?php

declare(strict_types=1);

namespace RouletteEngine\Collector;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use RouletteEngine\Persistence\RoundRepository;
use RouletteEngine\Roulette\Domain\Round;
use RouletteEngine\Roulette\Source\RoundsSource;

final class RoundCollector
{
    private readonly Closure $clock;

    public function __construct(
        private readonly RoundsSource $source,
        private readonly RoundRepository $repository,
        private readonly string $tableId,
        private readonly int $staleAfterSeconds = 180,
        private readonly int $gapThresholdSeconds = 90,
        ?callable $clock = null,
        private readonly RoundMonitor $monitor = new RoundMonitor(),
    ) {
        $this->clock = $clock !== null
            ? Closure::fromCallable($clock)
            : static fn (): DateTimeImmutable => new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    public function collectOnce(): CollectionReport
    {
        $fetchStartedAt = hrtime(true);
        $rounds = $this->source->fetch();
        $fetchDurationMilliseconds = (int) round((hrtime(true) - $fetchStartedAt) / 1_000_000);
        usort($rounds, static function (Round $left, Round $right): int {
            return ($left->settledAt <=> $right->settledAt)
                ?: ($left->roundId <=> $right->roundId);
        });
        $now = ($this->clock)()->setTimezone(new DateTimeZone('UTC'));
        $latestStored = $this->repository->latestSettledAt($this->tableId);
        $latestIncoming = $rounds === [] ? null : $rounds[array_key_last($rounds)]->settledAt;
        $age = $latestIncoming === null
            ? null
            : max(0, $now->getTimestamp() - $latestIncoming->getTimestamp());
        $stale = $latestIncoming === null || $age > $this->staleAfterSeconds;
        $sourceBehindCheckpoint = $latestStored !== null
            && $latestIncoming !== null
            && $latestIncoming < $latestStored;

        $alreadyProcessed = [];
        if ($latestStored !== null) {
            foreach ($rounds as $round) {
                if ($round->settledAt <= $latestStored) {
                    $alreadyProcessed[$round->roundId] = true;
                }
            }
        }
        $monitorReport = $this->monitor->classify($rounds, $alreadyProcessed, $this->gapThresholdSeconds);
        $newRounds = $monitorReport['new_rounds'];
        $gaps = $this->detectGaps($rounds, $latestStored);
        $this->repository->persist($rounds, $now);

        return new CollectionReport(
            count($rounds),
            count($rounds),
            $stale,
            $age,
            $sourceBehindCheckpoint,
            $gaps,
            $monitorReport['duplicates'],
            $newRounds,
            $rounds,
            $fetchDurationMilliseconds
        );
    }

    /**
     * @param list<Round> $rounds Chronologically ordered by the parser.
     * @return list<int>
     */
    private function detectGaps(array $rounds, ?DateTimeImmutable $latestStored): array
    {
        $gaps = [];
        $previous = $latestStored;

        foreach ($rounds as $round) {
            if ($previous !== null && $round->settledAt > $previous) {
                $seconds = $round->settledAt->getTimestamp() - $previous->getTimestamp();
                if ($seconds > $this->gapThresholdSeconds) {
                    $gaps[] = $seconds;
                }
            }

            if ($previous === null || $round->settledAt > $previous) {
                $previous = $round->settledAt;
            }
        }

        return $gaps;
    }
}
