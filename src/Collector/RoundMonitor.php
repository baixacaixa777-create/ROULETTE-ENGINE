<?php

declare(strict_types=1);

namespace RouletteEngine\Collector;

use DateTimeImmutable;
use RouletteEngine\Roulette\Domain\Round;

final class RoundMonitor
{
    /**
     * @param list<Round> $rounds
     * @param array<string,true> $alreadyProcessedIds durable IDs loaded from persistence
     * @return array{new_rounds:list<Round>,duplicates:int,latest_settled_at:?DateTimeImmutable,gap_seconds:list<int>}
     */
    public function classify(array $rounds, array $alreadyProcessedIds = [], int $gapThresholdSeconds = 90): array
    {
        if ($gapThresholdSeconds < 1) {
            throw new \InvalidArgumentException('Gap threshold must be positive.');
        }
        $seen = $alreadyProcessedIds;
        $new = [];
        $duplicates = 0;
        foreach ($rounds as $round) {
            if (isset($seen[$round->roundId])) {
                $duplicates++;
                continue;
            }
            $seen[$round->roundId] = true;
            $new[] = $round;
        }
        usort($new, static fn (Round $a, Round $b): int => $a->settledAt <=> $b->settledAt);
        $gaps = [];
        for ($i = 1, $n = count($new); $i < $n; $i++) {
            $gap = $new[$i]->settledAt->getTimestamp() - $new[$i - 1]->settledAt->getTimestamp();
            if ($gap > $gapThresholdSeconds) {
                $gaps[] = $gap;
            }
        }
        return [
            'new_rounds' => $new,
            'duplicates' => $duplicates,
            'latest_settled_at' => $new === [] ? null : $new[array_key_last($new)]->settledAt,
            'gap_seconds' => $gaps,
        ];
    }
}
