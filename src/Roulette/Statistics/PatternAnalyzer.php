<?php

declare(strict_types=1);

namespace RouletteEngine\Roulette\Statistics;

use RouletteEngine\Roulette\Domain\Round;

final class PatternAnalyzer
{
    /**
     * @param list<Round> $rounds Chronological, observed rounds only.
     * @return array<string, mixed>
     */
    public function analyze(array $rounds): array
    {
        $counts = [1 => 0, 2 => 0, 3 => 0];
        $zeroCount = 0;
        $streaks = [];
        $transitions = [];
        $previous = null;
        $hasPrevious = false;
        $currentStreak = ['column' => null, 'length' => 0];
        $maxAbsence = [1 => 0, 2 => 0, 3 => 0];
        $maxAbsenceBetweenHits = [1 => 0, 2 => 0, 3 => 0];
        $lastSeenIndex = [1 => null, 2 => null, 3 => null];

        foreach ($rounds as $index => $round) {
            $column = $round->columnNo;
            if ($column === null) {
                $zeroCount++;
            } else {
                $counts[$column]++;
                if ($lastSeenIndex[$column] !== null) {
                    $maxAbsenceBetweenHits[$column] = max(
                        $maxAbsenceBetweenHits[$column],
                        $index - $lastSeenIndex[$column] - 1
                    );
                }
                $lastSeenIndex[$column] = $index;
            }

            if ($column === $currentStreak['column']) {
                $currentStreak['length']++;
            } else {
                if ($currentStreak['length'] > 0) {
                    $streaks[] = $currentStreak;
                }
                $currentStreak = ['column' => $column, 'length' => 1];
            }

            if ($hasPrevious) {
                $key = $previous === null ? 'zero' : (string) $previous;
                $next = $column === null ? 'zero' : (string) $column;
                $transitions[$key][$next] = ($transitions[$key][$next] ?? 0) + 1;
            }
            $previous = $column;
            $hasPrevious = true;
        }
        if ($currentStreak['length'] > 0) {
            $streaks[] = $currentStreak;
        }

        $length = count($rounds);
        foreach ([1, 2, 3] as $column) {
            $maxAbsence[$column] = $lastSeenIndex[$column] === null
                ? $length
                : max(0, $length - 1 - $lastSeenIndex[$column]);
        }
        $maxAbsenceInSample = [];
        foreach ([1, 2, 3] as $column) {
            $maxAbsenceInSample[$column] = max($maxAbsence[$column], $maxAbsenceBetweenHits[$column]);
        }

        return [
            'sample_size' => $length,
            'column_counts' => $counts,
            'zero_count' => $zeroCount,
            'column_distribution' => [
                'C1' => ['count' => $counts[1], 'frequency' => $length === 0 ? 0.0 : (float) $counts[1] / $length],
                'C2' => ['count' => $counts[2], 'frequency' => $length === 0 ? 0.0 : (float) $counts[2] / $length],
                'C3' => ['count' => $counts[3], 'frequency' => $length === 0 ? 0.0 : (float) $counts[3] / $length],
                'zero' => ['count' => $zeroCount, 'frequency' => $length === 0 ? 0.0 : (float) $zeroCount / $length],
            ],
            'observed_frequencies' => array_map(
                static fn (int $count): float => $length === 0 ? 0.0 : $count / $length,
                $counts
            ),
            'alternations' => $this->alternations($rounds),
            'streaks' => $streaks,
            'current_streak' => $currentStreak,
            'trailing_absence' => $maxAbsence,
            'maximum_absence_in_sample' => $maxAbsenceInSample,
            'transitions' => $transitions,
            'interpretation' => 'Descriptive history only; frequencies are not future probabilities.',
        ];
    }

    /** @param list<Round> $rounds */
    private function alternations(array $rounds): int
    {
        $count = 0;
        for ($i = 1, $size = count($rounds); $i < $size; $i++) {
            if ($rounds[$i - 1]->columnNo !== null
                && $rounds[$i]->columnNo !== null
                && $rounds[$i - 1]->columnNo !== $rounds[$i]->columnNo) {
                $count++;
            }
        }
        return $count;
    }
}
