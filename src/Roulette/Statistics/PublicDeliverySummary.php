<?php

declare(strict_types=1);

namespace RouletteEngine\Roulette\Statistics;

use DateTimeImmutable;
use RouletteEngine\Support\DailyReportCalendar;

final class PublicDeliverySummary
{
    public function summarize(string $date, array $checkpoints): array
    {
        // Reuse the existing chronological validation.
        (new DailyCycleSummary())->summarize($date, $checkpoints);

        $period = (new DailyReportCalendar())->period($date);

        $empty = [
            'wins_direct' => 0,
            'wins_g1' => 0,
            'losses' => 0,
            'first_misses' => 0,
            'resets' => 0,
        ];

        $groups = [
            PublicDeliveryAudit::VERIFIED => $empty,
            PublicDeliveryAudit::UNVERIFIED => $empty,
            PublicDeliveryAudit::INCONCLUSIVE => $empty,
        ];

        $eventMap = [
            'direct' => 'wins_direct',
            'g1' => 'wins_g1',
            'red' => 'losses',
            'g1_pending' => 'first_misses',
            'gap_reset' => 'resets',
            'unverified_reset' => 'resets',
        ];

        foreach ($checkpoints as $state) {
            $time = new DateTimeImmutable($state['last_settled_at']);

            if ($time < $period['start']
                || $time >= $period['end']) {
                continue;
            }

            foreach ($state['last_events'] as $event) {
                $type = $event['type'];

                if (!isset($eventMap[$type])) {
                    continue;
                }

                if (!in_array($type, [
                    'gap_reset', 'unverified_reset',
                ], true)
                    && ($event['mode_id'] ?? null) !== 'modo_duplo') {
                    continue;
                }

                $audit = $event['public_audit'] ?? null;

                $status = PublicDeliveryAudit::UNVERIFIED;

                if (is_array($audit)
                    && ($audit['version'] ?? null) === 1) {
                    $candidate = $audit['status'] ?? null;

                    $status = is_string($candidate)
                        && isset($groups[$candidate])
                        ? $candidate
                        : PublicDeliveryAudit::INCONCLUSIVE;
                }

                if (in_array($type, [
                    'gap_reset', 'unverified_reset',
                ], true)
                    && $status === PublicDeliveryAudit::VERIFIED) {
                    $status = PublicDeliveryAudit::INCONCLUSIVE;
                }

                $groups[$status][$eventMap[$type]]++;
            }
        }

        $verified = $groups[PublicDeliveryAudit::VERIFIED];

        $resolved = $verified['wins_direct']
            + $verified['wins_g1']
            + $verified['losses'];

        return [
            'audit_version' => 1,
            'date' => $date,
            'timezone' => 'America/Sao_Paulo',
            'counts' => $verified,
            'resolved' => $resolved,
            'groups' => $groups,
        ];
    }
}
