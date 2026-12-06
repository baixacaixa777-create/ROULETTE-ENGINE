<?php

declare(strict_types=1);

namespace RouletteEngine\Persistence;

use DateTimeImmutable;
use RouletteEngine\Roulette\Domain\Round;

interface RoundRepository
{
    public function latestSettledAt(string $tableId): ?DateTimeImmutable;

    /** @param list<Round> $rounds */
    public function persist(array $rounds, DateTimeImmutable $collectedAt): void;
}
