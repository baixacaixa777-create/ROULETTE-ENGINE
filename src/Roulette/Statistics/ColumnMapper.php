<?php

declare(strict_types=1);

namespace RouletteEngine\Roulette\Statistics;

use InvalidArgumentException;

final class ColumnMapper
{
    public function map(int $number): ?int
    {
        if ($number < 0 || $number > 36) {
            throw new InvalidArgumentException('Roulette number must be between 0 and 36.');
        }

        return $number === 0 ? null : (($number - 1) % 3) + 1;
    }
}
