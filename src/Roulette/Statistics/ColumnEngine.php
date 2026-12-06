<?php

declare(strict_types=1);

namespace RouletteEngine\Roulette\Statistics;

use RouletteEngine\Roulette\Domain\Round;

final class ColumnEngine
{
    public function __construct(
        private readonly PatternAnalyzer $patterns = new PatternAnalyzer(),
    ) {
    }

    /** @param list<Round> $rounds */
    public function analyze(array $rounds, int $windowSize = 100): array
    {
        if ($windowSize < 1) {
            throw new \InvalidArgumentException('Window size must be positive.');
        }
        $window = array_slice($rounds, -$windowSize);
        $analysis = $this->patterns->analyze($window);
        $analysis['window_size_configured'] = $windowSize;
        $analysis['theoretical_fair_wheel_net_return_per_unit_stake'] = (3 * (12 / 37)) - 1;
        $analysis['theoretical_single_column_hit_baseline'] = 12 / 37;
        $analysis['baseline_note'] = 'Theoretical fair-wheel reference only; historical maximum frequency is not tested against it.';
        return $analysis;
    }
}
