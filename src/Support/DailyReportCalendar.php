<?php

declare(strict_types=1);

namespace RouletteEngine\Support;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Calendar boundaries only. Persisting and delivering reports are separate operations.
 */
final class DailyReportCalendar
{
    private readonly DateTimeZone $zone;

    public function __construct()
    {
        $this->zone = new DateTimeZone('America/Sao_Paulo');
    }

    public function timezone(): DateTimeZone
    {
        return $this->zone;
    }

    /** @return array{date:string,start:DateTimeImmutable,end:DateTimeImmutable} */
    public function period(string $date): array
    {
        $start = DateTimeImmutable::createFromFormat('!Y-m-d', $date, $this->zone);
        if ($start === false || $start->format('Y-m-d') !== $date) {
            throw new InvalidArgumentException('Invalid report date.');
        }
        $utc = new DateTimeZone('UTC');
        return [
            'date' => $date,
            'start' => $start->setTimezone($utc),
            'end' => $start->modify('+1 day')->setTimezone($utc),
        ];
    }

    public function lastCompletedDate(DateTimeImmutable $now): string
    {
        return $now->setTimezone($this->zone)->setTime(0, 0)->modify('-1 day')->format('Y-m-d');
    }

    public function nextClose(DateTimeImmutable $now): DateTimeImmutable
    {
        return $now->setTimezone($this->zone)->setTime(0, 0)->modify('+1 day');
    }

    /** @return list<string> Missing dates after a known closed date, through yesterday. */
    public function dueDates(string $lastClosedDate, DateTimeImmutable $now): array
    {
        $this->period($lastClosedDate);
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $lastClosedDate, $this->zone);
        $last = $this->lastCompletedDate($now);
        $dates = [];
        for ($date = $date->modify('+1 day'); $date->format('Y-m-d') <= $last; $date = $date->modify('+1 day')) {
            $dates[] = $date->format('Y-m-d');
        }
        return $dates;
    }

    /** @param list<string> $closedDates @return list<string> */
    public function missingDates(array $closedDates, DateTimeImmutable $now): array
    {
        $last = $this->lastCompletedDate($now);
        if ($closedDates === []) {
            return [$last];
        }
        sort($closedDates);
        $latest = end($closedDates);
        if (!is_string($latest)) {
            return [$last];
        }
        return $this->dueDates($latest, $now);
    }
}
