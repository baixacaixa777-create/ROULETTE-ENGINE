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
    ) {
        $this->clock = $clock !== null
            ? Closure::fromCallable($clock)
            : static fn (): DateTimeImmutable => new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    public function collectOnce(): CollectionReport
    {
        $rounds = $this->source->fetch();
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

        $gaps = $this->detectGaps($rounds, $latestStored);
        $this->repository->persist($rounds, $now);

        return new CollectionReport(
            count($rounds),
            count($rounds),
            $stale,
            $age,
            $sourceBehindCheckpoint,
            $gaps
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
