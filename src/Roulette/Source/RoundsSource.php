<?php

declare(strict_types=1);

namespace RouletteEngine\Roulette\Source;

use RouletteEngine\Roulette\Domain\Round;

interface RoundsSource
{
    /** @return list<Round> */
    public function fetch(): array;
}
