<?php

declare(strict_types=1);

namespace RouletteEngine\Roulette\Statistics;

final class ValidationEngine
{
    /** @return array{training:list<mixed>,validation:list<mixed>,split_index:int} */
    public function chronologicalSplit(array $observations, float $trainingFraction = 0.7): array
    {
        if ($trainingFraction <= 0 || $trainingFraction >= 1) {
            throw new \InvalidArgumentException('Training fraction must be between 0 and 1.');
        }
        $split = (int) floor(count($observations) * $trainingFraction);
        return [
            'training' => array_slice($observations, 0, $split),
            'validation' => array_slice($observations, $split),
            'split_index' => $split,
        ];
    }

    /** Wilson score interval for a proportion; uses 95% normal quantile by default. */
    public function proportionInterval(int $successes, int $trials, float $z = 1.959963984540054): ?array
    {
        if ($trials < 0 || $successes < 0 || $successes > $trials || $z <= 0) {
            throw new \InvalidArgumentException('Invalid binomial sample.');
        }
        if ($trials === 0) {
            return null;
        }
        $p = $successes / $trials;
        $z2 = $z * $z;
        $denominator = 1 + $z2 / $trials;
        $center = ($p + $z2 / (2 * $trials)) / $denominator;
        $margin = $z * sqrt(($p * (1 - $p) / $trials) + ($z2 / (4 * $trials * $trials))) / $denominator;
        return ['lower' => max(0.0, $center - $margin), 'upper' => min(1.0, $center + $margin)];
    }

    /** Against a single chosen European column, chance is 12/37 because zero loses. */
    public function compareColumnHitRate(int $hits, int $trials): array
    {
        $interval = $this->proportionInterval($hits, $trials);
        $baseline = 12 / 37;
        return [
            'observed_rate' => $trials === 0 ? null : $hits / $trials,
            'chance_baseline' => $baseline,
            'observed_minus_baseline' => $trials === 0 ? null : ($hits / $trials) - $baseline,
            'confidence_95' => $interval,
            'warning' => 'Baseline assumes a fair single-zero wheel; historical comparison does not predict future outcomes.',
        ];
    }
}
