<?php

declare(strict_types=1);

namespace RouletteEngine\Roulette\Domain;

use DateTimeImmutable;
use DateTimeZone;
use JsonException;
use RouletteEngine\Roulette\Statistics\ColumnMapper;

final class RoundParser
{
    private const RED_NUMBERS = [
        1, 3, 5, 7, 9, 12, 14, 16, 18, 19,
        21, 23, 25, 27, 30, 32, 34, 36,
    ];

    public function __construct(private readonly string $configuredTableId)
    {
        if ($configuredTableId === '') {
            throw new \InvalidArgumentException('A roulette table ID is required.');
        }
    }

    /** @return list<Round> */
    public function parseJson(string $json): array
    {
        try {
            $records = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidRoundDataException('The roulette API returned invalid JSON.', 0, $exception);
        }

        if (!is_array($records) || !array_is_list($records)) {
            throw new InvalidRoundDataException('The roulette API response must be a JSON array.');
        }

        return $this->parseRecords($records);
    }

    /**
     * @param list<mixed> $records
     * @return list<Round>
     */
    public function parseRecords(array $records): array
    {
        $roundsById = [];

        foreach ($records as $record) {
            if (!is_array($record) || !is_array($record['data'] ?? null)) {
                throw new InvalidRoundDataException('A roulette API event has an invalid structure.');
            }

            $data = $record['data'];
            $table = $data['table'] ?? null;
            $tableId = is_array($table) ? ($table['id'] ?? null) : null;
            if (!is_string($tableId)) {
                throw new InvalidRoundDataException('A roulette API event has no table ID.');
            }

            if ($tableId !== $this->configuredTableId) {
                continue;
            }

            $status = $data['status'] ?? null;
            if (!is_string($status) || strtolower($status) !== 'resolved') {
                continue;
            }

            $roundId = $this->requiredString($record, 'id');
            if (array_key_exists($roundId, $roundsById)) {
                continue;
            }

            $roundsById[$roundId] = $this->parseResolvedRound(
                $record,
                $data,
                $tableId
            );
        }

        $rounds = array_values($roundsById);
        usort($rounds, static function (Round $left, Round $right): int {
            return ($left->settledAt <=> $right->settledAt)
                ?: ($left->startedAt <=> $right->startedAt)
                ?: ($left->roundId <=> $right->roundId);
        });

        return $rounds;
    }

    /** @param array<string, mixed> $record @param array<string, mixed> $data */
    private function parseResolvedRound(array $record, array $data, string $tableId): Round
    {
        $outcome = $data['result']['outcome'] ?? null;
        if (!is_array($outcome)) {
            throw new InvalidRoundDataException('A resolved roulette event has no outcome.');
        }

        $number = $outcome['number'] ?? null;
        if (!is_int($number) || $number < 0 || $number > 36) {
            throw new InvalidRoundDataException('A roulette outcome number is outside 0..36.');
        }
        $columnNo = (new ColumnMapper())->map($number);

        $expectedColor = $number === 0
            ? 'green'
            : (in_array($number, self::RED_NUMBERS, true) ? 'red' : 'black');
        $expectedParity = $number === 0
            ? 'zero'
            : (($number % 2) === 0 ? 'even' : 'odd');

        // A resolved source event may provide only the winning number.
        // Color and parity are deterministic for European roulette; supplied
        // labels are still validated below.
        $colorValue = $outcome['color'] ?? null;
        if ($colorValue === null) {
            $color = $expectedColor;
        } elseif (!is_string($colorValue) || trim($colorValue) === '') {
            throw new InvalidRoundDataException('A roulette outcome has an invalid color.');
        } else {
            $color = strtolower($colorValue);
        }

        $parityValue = $outcome['type'] ?? null;
        if ($parityValue === null) {
            $parity = $expectedParity;
        } elseif (!is_string($parityValue) || trim($parityValue) === '') {
            throw new InvalidRoundDataException('A roulette outcome has invalid parity.');
        } else {
            $parity = strtolower($parityValue);
            if ($number === 0 && $parity === 'none') {
                // The observed source labels zero parity as "None".
                $parity = 'zero';
            }
        }

        if (!in_array($color, ['red', 'black', 'green'], true) || $color !== $expectedColor) {
            throw new InvalidRoundDataException('A roulette outcome has an invalid color.');
        }

        if (!in_array($parity, ['odd', 'even', 'zero'], true) || $parity !== $expectedParity) {
            throw new InvalidRoundDataException('A roulette outcome has invalid parity.');
        }

        $startedAt = $this->parseTimestamp($data['startedAt'] ?? null);
        $settledAt = $this->parseTimestamp($data['settledAt'] ?? null);
        if ($settledAt < $startedAt) {
            throw new InvalidRoundDataException('A roulette round settles before it starts.');
        }

        return new Round(
            $this->requiredString($record, 'id'),
            $tableId,
            $number,
            $columnNo,
            $color,
            $parity,
            $startedAt,
            $settledAt
        );
    }

    /** @param array<string, mixed> $value */
    private function requiredString(array $value, string $key): string
    {
        $candidate = $value[$key] ?? null;
        if (!is_string($candidate) || trim($candidate) === '') {
            throw new InvalidRoundDataException('A required roulette API field is missing.');
        }

        return $candidate;
    }

    private function parseTimestamp(mixed $value): DateTimeImmutable
    {
        if (!is_string($value) || trim($value) === '') {
            throw new InvalidRoundDataException('A roulette API timestamp is missing.');
        }

        try {
            if (preg_match(
                '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})$/',
                $value
            ) !== 1) {
                throw new \UnexpectedValueException();
            }

            $timestamp = new DateTimeImmutable($value);
            $parseErrors = DateTimeImmutable::getLastErrors();
            if (is_array($parseErrors) && ($parseErrors['warning_count'] > 0 || $parseErrors['error_count'] > 0)) {
                throw new \UnexpectedValueException();
            }

            return $timestamp->setTimezone(new DateTimeZone('UTC'));
        } catch (\Throwable $exception) {
            throw new InvalidRoundDataException('A roulette API timestamp is invalid.', 0, $exception);
        }
    }
}
