<?php

declare(strict_types=1);

namespace RouletteEngine\Roulette\Statistics;

final class PerformanceTracker
{
    /** @param list<array<string,mixed>> $simulationRuns */
    public function summarize(array $simulationRuns): array
    {
        $runs = [];
        foreach ($simulationRuns as $run) {
            if (($run['mode'] ?? null) !== 'virtual_only' || !isset($run['simulation_id'], $run['metrics'])) {
                throw new \InvalidArgumentException('Performance history accepts only auditable virtual simulations.');
            }
            if (in_array($run['metrics']['evaluation_type'] ?? null, ['delivery_claim', 'corvo_cycle_decision'], true)) {
                continue;
            }
            $runs[] = [
                'simulation_id' => $run['simulation_id'],
                'table_id' => $run['table_id'] ?? null,
                'created_at' => $run['created_at'] ?? null,
                'metrics' => $run['metrics'],
            ];
        }
        return ['run_count' => count($runs), 'runs' => $runs];
    }
}
