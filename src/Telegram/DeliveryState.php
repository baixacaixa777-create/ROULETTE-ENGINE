<?php

declare(strict_types=1);

namespace RouletteEngine\Telegram;

use LogicException;

/**
 * Delivery transitions only; durable compare-and-set and transport integration
 * are required before this can be used to coordinate multiple workers.
 */
final class DeliveryState
{
    public const PENDING = 'PENDING';
    public const SENDING = 'SENDING';
    public const SENT = 'SENT';
    public const FAILED = 'FAILED';
    public const UNKNOWN = 'UNKNOWN';

    public static function transition(string $current, string $next): string
    {
        $allowed = [
            self::PENDING => [self::SENDING],
            self::SENDING => [self::SENT, self::FAILED, self::UNKNOWN],
            self::FAILED => [self::SENDING],
            self::UNKNOWN => [],
            self::SENT => [],
        ];
        if (!isset($allowed[$current]) || !in_array($next, $allowed[$current], true)) {
            throw new LogicException('Invalid delivery state transition.');
        }
        return $next;
    }

    /** An interrupted in-flight request cannot safely be retried automatically. */
    public static function afterInterruptedAttempt(string $current): string
    {
        return $current === self::SENDING ? self::transition($current, self::UNKNOWN) : $current;
    }
}
