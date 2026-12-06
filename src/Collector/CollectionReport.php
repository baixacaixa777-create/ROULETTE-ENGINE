<?php

declare(strict_types=1);

namespace RouletteEngine\Collector;

final class CollectionReport
{
    /** @param list<int> $gapSeconds */
    public function __construct(
        public readonly int $fetchedCount,
        public readonly int $submittedCount,
        public readonly bool $stale,
        public readonly ?int $latestAgeSeconds,
        public readonly bool $sourceBehindCheckpoint,
        public readonly array $gapSeconds,
    ) {
    }
}
