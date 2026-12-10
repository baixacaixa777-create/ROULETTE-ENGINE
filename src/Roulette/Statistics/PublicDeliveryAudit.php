<?php

declare(strict_types=1);

namespace RouletteEngine\Roulette\Statistics;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

final class PublicDeliveryAudit
{
    public const VERIFIED = 'VERIFIED';
    public const UNVERIFIED = 'UNVERIFIED';
    public const INCONCLUSIVE = 'INCONCLUSIVE';

    public static function classify(
        string $eventType,
        ?array $projection,
        ?DateTimeImmutable $firstStartedAt,
        ?array $retry = null,
        ?DateTimeImmutable $retryStartedAt = null,
        ?DateTimeImmutable $baseSettledAt = null,
        ?DateTimeImmutable $firstSettledAt = null,
    ): array {
        if (!in_array($eventType, [
            'direct',
            'g1_pending',
            'g1',
            'red',
            'gap_reset',
            'unverified_reset',
        ], true)) {
            throw new InvalidArgumentException(
                'Unsupported public audit event.'
            );
        }

        $initialAck = self::acknowledgedAt($projection);

        if ($initialAck === null) {
            return self::result(
                self::UNVERIFIED,
                'projection_not_confirmed'
            );
        }

        if (in_array($eventType, [
            'gap_reset', 'unverified_reset',
        ], true)) {
            return self::result(
                self::INCONCLUSIVE,
                'round_continuity_not_verified'
            );
        }

        if ($baseSettledAt === null
            || $firstStartedAt === null
            || $firstSettledAt === null
            || $firstStartedAt >= $firstSettledAt
            || $initialAck < $baseSettledAt
            || $initialAck >= $firstStartedAt) {
            return self::result(
                self::INCONCLUSIVE,
                'projection_timing_not_verified'
            );
        }

        if (in_array($eventType, ['g1', 'red'], true)) {
            $retryAck = self::acknowledgedAt($retry);

            if ($retryAck === null) {
                return self::result(
                    self::INCONCLUSIVE,
                    'g1_not_confirmed'
                );
            }

            if ($retryStartedAt === null
                || $retryAck < $firstSettledAt
                || $retryAck >= $retryStartedAt) {
                return self::result(
                    self::INCONCLUSIVE,
                    'g1_timing_not_verified'
                );
            }
        }

        return self::result(
            self::VERIFIED,
            'publication_confirmed_before_round'
        );
    }

    private static function acknowledgedAt(
        ?array $receipt
    ): ?DateTimeImmutable {
        if (($receipt['status'] ?? null) !== 'SENT'
            || !is_int($receipt['message_id'] ?? null)
            || $receipt['message_id'] < 1
            || !is_string($receipt['acknowledged_at'] ?? null)) {
            return null;
        }

        $value = $receipt['acknowledged_at'];

        $date = DateTimeImmutable::createFromFormat(
            '!Y-m-d\TH:i:s.u\Z',
            $value,
            new DateTimeZone('UTC')
        );

        if ($date === false
            || $date->format('Y-m-d\TH:i:s.u\Z') !== $value) {
            return null;
        }

        return $date;
    }

    private static function result(
        string $status,
        string $reason
    ): array {
        return [
            'status' => $status,
            'reason' => $reason,
        ];
    }
}
