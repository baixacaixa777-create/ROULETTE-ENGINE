<?php

declare(strict_types=1);

namespace RouletteEngine\Roulette\Statistics;

final class RiskEngine
{
    /**
     * @param list<int> $netUnits One result per virtual trial; losses must be included.
     * @return array{trials:int,net_units:int,return_on_stake:?float,mean_units:?float,variance:?float,max_drawdown_units:int,losses:int,wins:int}
     */
    public function summarize(array $netUnits, int $stakePerTrial = 1): array
    {
        if ($stakePerTrial < 1) {
            throw new \InvalidArgumentException('Stake per trial must be positive.');
        }

        $equity = 0;
        $peak = 0;
        $maxDrawdown = 0;
        $wins = 0;
        $losses = 0;
        foreach ($netUnits as $net) {
            $equity += $net;
            $peak = max($peak, $equity);
            $maxDrawdown = max($maxDrawdown, $peak - $equity);
            $net > 0 ? $wins++ : ($net < 0 ? $losses++ : null);
        }

        $n = count($netUnits);
        $sum = array_sum($netUnits);
        $mean = $n === 0 ? null : $sum / $n;
        $variance = null;
        if ($n > 0) {
            $variance = array_sum(array_map(
                static fn (int $value): float => ($value - $mean) ** 2,
                $netUnits
            )) / $n;
        }

        return [
            'trials' => $n,
            'net_units' => $sum,
            'return_on_stake' => $n === 0 ? null : $sum / ($n * $stakePerTrial),
            'mean_units' => $mean,
            'variance' => $variance,
            'max_drawdown_units' => $maxDrawdown,
            'losses' => $losses,
            'wins' => $wins,
        ];
    }
}
