<?php

declare(strict_types=1);

namespace RouletteEngine\Collector;

use RouletteEngine\Roulette\Domain\Round;

final class CollectionReport
{
    /** @param list<int> $gapSeconds @param list<Round> $newRounds @param list<Round> $observedRounds */
    public function __construct(
        public readonly int $fetchedCount,
        public readonly int $submittedCount,
        public readonly bool $stale,
        public readonly ?int $latestAgeSeconds,
        public readonly bool $sourceBehindCheckpoint,
        public readonly array $gapSeconds,
        public readonly int $duplicateCount = 0,
        public readonly array $newRounds = [],
        public readonly array $observedRounds = [],
        public readonly int $fetchDurationMilliseconds = 0,
    ) {
    }
}
