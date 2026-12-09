<?php

declare(strict_types=1);

namespace RouletteEngine\Roulette\Statistics;

use DateTimeImmutable;
use InvalidArgumentException;
use RouletteEngine\Support\DailyReportCalendar;

/**
 * Summarizes supplied durable cycle checkpoints by outcome time.
 * The caller must establish that the checkpoint set is complete before publishing.
 */
final class DailyCycleSummary
{
    /**
     * @param list<array<string,mixed>> $checkpoints Chronological operational states.
     * @return array<string,mixed>
     */
    public function summarize(string $date, array $checkpoints): array
    {
        $period = (new DailyReportCalendar())->period($date);
        $counts = ['wins_direct' => 0, 'wins_g1' => 0, 'losses' => 0, 'inconclusive' => 0];
        $seen = [];
        $previous = null;
        $pendingAtClose = null;
        foreach ($checkpoints as $state) {
            if (!is_array($state)) {
                throw new InvalidArgumentException('Invalid operational checkpoint.');
            }
            $id = $state['last_processed_round_id'] ?? null;
            $timestamp = $state['last_settled_at'] ?? null;
            $events = $state['last_events'] ?? null;
            if (!is_string($id) || $id === '' || !is_string($timestamp) || !is_array($events) || !array_is_list($events)) {
                throw new InvalidArgumentException('Invalid operational checkpoint.');
            }
            // Relative or timezone-less strings depend on the executing machine's
            // clock and timezone, and can silently assign an outcome to the wrong day.
            if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})$/D', $timestamp) !== 1) {
                throw new InvalidArgumentException('Invalid checkpoint timestamp.');
            }
            try {
                $time = new DateTimeImmutable($timestamp);
                $errors = DateTimeImmutable::getLastErrors();
                if ($errors !== false && ($errors['warning_count'] !== 0 || $errors['error_count'] !== 0)) {
                    throw new InvalidArgumentException('Invalid checkpoint timestamp.');
                }
            } catch (\Exception $exception) {
                throw new InvalidArgumentException('Invalid checkpoint timestamp.', 0, $exception);
            }
            if (isset($seen[$id]) || ($previous !== null && ($time < $previous[0]
                || ($time == $previous[0] && strcmp($id, $previous[1]) <= 0)))) {
                throw new InvalidArgumentException('Operational checkpoints must be unique and chronological.');
            }
            $seen[$id] = true;
            $previous = [$time, $id];
            foreach ($events as $event) {
                if (!is_array($event) || !is_string($event['type'] ?? null) || $event['type'] === '') {
                    throw new InvalidArgumentException('Invalid checkpoint event.');
                }
            }
            if (array_key_exists('pending', $state) && $state['pending'] !== null && !is_array($state['pending'])) {
                throw new InvalidArgumentException('Invalid pending cycle.');
            }
            if ($time < $period['end']) {
                $pendingAtClose = $state['pending'] ?? null;
            }
            if ($time < $period['start'] || $time >= $period['end']) {
                continue;
            }
            foreach ($events as $event) {
                $type = $event['type'];
                if (in_array($type, ['direct', 'g1', 'red'], true)
                    && ($event['mode_id'] ?? null) === 'modo_duplo') {
                    $key = ['direct' => 'wins_direct', 'g1' => 'wins_g1', 'red' => 'losses'][$type];
                    $counts[$key]++;
                } elseif (in_array($type, ['gap_reset', 'unverified_reset'], true)) {
                    $counts['inconclusive']++;
                }
            }
        }
        $resolved = $counts['wins_direct'] + $counts['wins_g1'] + $counts['losses'];
        return [
            'date' => $date,
            'timezone' => 'America/Sao_Paulo',
            'counts' => $counts,
            'resolved' => $resolved,
            'hit_rate' => $resolved === 0 ? null : ($counts['wins_direct'] + $counts['wins_g1']) / $resolved,
            'pending_at_close' => $pendingAtClose,
        ];
    }
}
