<?php

declare(strict_types=1);

namespace RouletteEngine\Telegram;

use Closure;
use Throwable;

/**
 * Adds optional visual messages without allowing sticker or reaction failures
 * to suppress the operational text. Delivery claims remain the caller's job.
 */
final class TelegramEventPublisher
{
    private const EVENTS = [
        'projection' => ['sticker' => 'projection.webp', 'emoji' => '👀'],
        'g1_pending' => ['sticker' => 'g1-pending.webp', 'emoji' => '🤔'],
        'direct' => ['sticker' => 'direct-win.webp', 'emoji' => '🎉'],
        'g1' => ['sticker' => null, 'emoji' => '🤝'],
        'red' => ['sticker' => 'red.webp', 'emoji' => '😢'],
        'cycle_report' => ['sticker' => null, 'emoji' => '🫡'],
    ];

    private readonly Closure $reportFailure;
    private readonly Closure $clock;
    private readonly Closure $sleeper;
    private ?int $lastMessageAttemptNanoseconds = null;

    public function __construct(
        private readonly TelegramService $telegram,
        private readonly string $stickerDirectory,
        ?callable $reportFailure = null,
        ?callable $clock = null,
        ?callable $sleeper = null,
    ) {
        $this->reportFailure = $reportFailure !== null
            ? Closure::fromCallable($reportFailure)
            : static function (string $stage, Throwable $exception): void {};
        $this->clock = $clock !== null ? Closure::fromCallable($clock) : static fn (): int => hrtime(true);
        $this->sleeper = $sleeper !== null
            ? Closure::fromCallable($sleeper)
            : static function (int $microseconds): void { usleep($microseconds); };
    }

    /**
     * The optional guard is checked before the sticker and again before the
     * text. If it becomes stale, remove the already-sent sticker when possible.
     */
    public function publish(
        string $event,
        string $html,
        array $keyboard,
        ?callable $isCurrent = null,
    ): array {
        $visual = self::EVENTS[$event] ?? null;
        if ($visual === null) {
            throw new \InvalidArgumentException('Telegram visual event is invalid.');
        }
        $stickerId = null;
        if ($visual['sticker'] !== null) {
            $this->waitForMessageSlot();
            if (!$this->isCurrent($isCurrent)) {
                return [
                    'status' => 'CANCELLED',
                    'message_id' => null,
                    'acknowledged_at' => null,
                ];
            }
            $this->recordMessageAttempt();
            try {
                $stickerId = $this->telegram->publishSticker(
                    rtrim($this->stickerDirectory, '/\\') . '/' . $visual['sticker']
                );
            } catch (Throwable $exception) {
                $this->report('sticker', $exception);
            }
        }

        $this->waitForMessageSlot();
        if (!$this->isCurrent($isCurrent)) {
            $this->removeSticker($stickerId);
            return [
                'status' => 'CANCELLED',
                'message_id' => null,
                'acknowledged_at' => null,
            ];
        }

        $this->recordMessageAttempt();
        try {
            $messageId = $this->telegram->publishHtml($html, $keyboard);
        } catch (Throwable $exception) {
            $this->removeSticker($stickerId);
            throw $exception;
        }

        $acknowledgedAt = $messageId !== null
            ? (new \DateTimeImmutable(
                'now', new \DateTimeZone('UTC')
            ))->format('Y-m-d\TH:i:s.u\Z')
            : null;

        foreach ([$stickerId, $messageId] as $id) {
            if ($id === null) {
                continue;
            }
            try {
                $this->telegram->react($id, $visual['emoji']);
            } catch (Throwable $exception) {
                $this->report('reaction', $exception);
            }
        }
        return [
            'status' => $messageId !== null
                ? 'SENT' : 'UNKNOWN',
            'message_id' => $messageId,
            'acknowledged_at' => $acknowledgedAt,
        ];
    }

    /** Sends an outage notice as a single photo and a best-effort reaction. */
    public function publishSourceUnavailable(string $photoPath): void
    {
        $this->waitForMessageSlot();
        $this->recordMessageAttempt();
        $messageId = $this->telegram->publishPhoto($photoPath);
        if ($messageId === null) {
            return;
        }
        try {
            $this->telegram->react($messageId, '⚡');
        } catch (Throwable $exception) {
            $this->report('reaction', $exception);
        }
    }

    /** Telegram recommends no more than one message per second in one chat. */
    private function waitForMessageSlot(): void
    {
        $now = ($this->clock)();
        if ($this->lastMessageAttemptNanoseconds !== null) {
            $remaining = 1_000_000_000 - ($now - $this->lastMessageAttemptNanoseconds);
            if ($remaining > 0) {
                ($this->sleeper)(intdiv($remaining + 999, 1_000));
            }
        }
    }

    private function recordMessageAttempt(): void
    {
        $this->lastMessageAttemptNanoseconds = ($this->clock)();
    }

    private function isCurrent(?callable $guard): bool
    {
        if ($guard === null) {
            return true;
        }
        try {
            return $guard() === true;
        } catch (Throwable $exception) {
            $this->report('freshness', $exception);
            return false;
        }
    }

    private function removeSticker(?int $id): void
    {
        if ($id === null) {
            return;
        }
        try {
            $this->telegram->deleteMessage($id);
        } catch (Throwable $exception) {
            $this->report('sticker_cleanup', $exception);
        }
    }

    private function report(string $stage, Throwable $exception): void
    {
        try {
            ($this->reportFailure)($stage, $exception);
        } catch (Throwable) {
            // Diagnostics must never prevent the operational message.
        }
    }
}
