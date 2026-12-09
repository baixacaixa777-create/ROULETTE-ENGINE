<?php

declare(strict_types=1);

namespace RouletteEngine\Collector;

/**
 * Records an unresolved cycle without turning missing evidence into a result.
 * The operational transition remains responsible for deciding whether evidence
 * is sufficient; this metadata is persisted with the existing checkpoint.
 */
final class RecoveryIntegrity
{
    /**
     * The current source has no documented sequence or completeness guarantee.
     * Do not advance a pending decision on snapshot adjacency alone: keep the
     * durable checkpoint intact until continuity can actually be established.
     *
     * @param array<string,mixed> $state
     */
    public static function requirePendingContinuity(array $state, bool $hasNewRounds): void
    {
        // Collection must continue. Pending results are settled only by the
        // worker's per-round adjacency check; uncertain gaps stay inconclusive.
    }

    /**
     * Checks adjacency within the observed snapshot, not completeness of the
     * upstream feed (which has no documented sequencing guarantee).
     * A long elapsed time alone does not prove that a round is missing.
     *
     * @param list<\RouletteEngine\Roulette\Domain\Round> $observed
     */
    public static function consecutiveInSnapshot(
        array $observed,
        string $previousId,
        \DateTimeImmutable $previousSettledAt,
        \RouletteEngine\Roulette\Domain\Round $current,
    ): bool {
        for ($i = 1, $count = count($observed); $i < $count; $i++) {
            $previous = $observed[$i - 1];
            $next = $observed[$i];
            if ($previous->roundId === $previousId && $previous->settledAt == $previousSettledAt
                && $next->roundId === $current->roundId
                && $next->tableId === $current->tableId
                && $next->number === $current->number
                && $next->columnNo === $current->columnNo
                && $next->color === $current->color
                && $next->parity === $current->parity
                && $next->startedAt == $current->startedAt
                && $next->settledAt == $current->settledAt) {
                return true;
            }
        }
        return false;
    }

    /** @param array{state:array<string,mixed>,events:list<array<string,mixed>>} $transition */
    public static function recordInconclusive(array $transition): array
    {
        foreach ($transition['events'] as $event) {
            $type = $event['type'] ?? null;
            if ($type !== 'gap_reset' && $type !== 'unverified_reset') {
                continue;
            }
            $previous = $transition['state']['recovery_integrity'] ?? [];
            $pending = is_array($event['pending'] ?? null) ? $event['pending'] : [];
            $round = $event['round'] ?? null;
            $baseId = is_string($pending['based_on_round_id'] ?? null) ? $pending['based_on_round_id'] : null;
            $observedId = $round instanceof \RouletteEngine\Roulette\Domain\Round ? $round->roundId : null;
            $reason = $type === 'gap_reset' ? 'unverified_history' : 'unverified_decision';
            $last = is_array($previous['last_inconclusive'] ?? null) ? $previous['last_inconclusive'] : [];
            if ($baseId !== null && ($last['base_round_id'] ?? null) === $baseId
                && ($last['observed_round_id'] ?? null) === $observedId
                && ($last['reason'] ?? null) === $reason) {
                continue;
            }
            $transition['state']['recovery_integrity'] = [
                'inconclusive_count' => max(0, (int) ($previous['inconclusive_count'] ?? 0)) + 1,
                'last_inconclusive' => [
                    'status' => 'INCONCLUSIVE',
                    'reason' => $reason,
                    'base_round_id' => $baseId,
                    'observed_round_id' => $observedId,
                    'observed_settled_at' => $round instanceof \RouletteEngine\Roulette\Domain\Round
                        ? $round->settledAt->format(DATE_ATOM) : null,
                    'pending_modes' => is_array($pending['modes'] ?? null) ? $pending['modes'] : [],
                ],
            ];
        }
        return $transition;
    }
}
