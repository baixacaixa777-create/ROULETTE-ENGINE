<?php

declare(strict_types=1);

namespace RouletteEngine\Roulette\Domain;

use DateTimeImmutable;
use DateTimeZone;

final class Round
{
    public function __construct(
        public readonly string $roundId,
        public readonly string $tableId,
        public readonly int $number,
        public readonly ?int $columnNo,
        public readonly string $color,
        public readonly string $parity,
        public readonly DateTimeImmutable $startedAt,
        public readonly DateTimeImmutable $settledAt,
    ) {
    }

    /** @return array<string, int|string> */
    public function toDatabaseRow(DateTimeImmutable $collectedAt): array
    {
        $utc = new DateTimeZone('UTC');

        return [
            'round_id' => $this->roundId,
            'table_id' => $this->tableId,
            'number' => $this->number,
            'color' => $this->color,
            'parity' => $this->parity,
            'started_at' => $this->startedAt->setTimezone($utc)->format('Y-m-d\TH:i:s.u\Z'),
            'settled_at' => $this->settledAt->setTimezone($utc)->format('Y-m-d\TH:i:s.u\Z'),
            'collected_at' => $collectedAt->setTimezone($utc)->format('Y-m-d\TH:i:s.u\Z'),
        ];
    }
}
