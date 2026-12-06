<?php

declare(strict_types=1);

namespace RouletteEngine\Telegram;

/** In-process duplicate/cooldown guard. Durable dedupe is intentionally not implied. */
final class TelegramNotificationGate
{
    private array $publishedFingerprints = [];
    private int $lastPublishedAt = 0;

    public function shouldPublish(string $fingerprint, int $minimumIntervalSeconds, ?int $now = null): bool
    {
        if ($minimumIntervalSeconds < 0 || $fingerprint === '') {
            throw new \InvalidArgumentException('Telegram notification gate arguments are invalid.');
        }
        $now ??= time();
        if (isset($this->publishedFingerprints[$fingerprint])) {
            return false;
        }
        if ($this->lastPublishedAt > 0 && $now - $this->lastPublishedAt < $minimumIntervalSeconds) {
            return false;
        }
        $this->publishedFingerprints[$fingerprint] = true;
        if (count($this->publishedFingerprints) > 1000) {
            array_shift($this->publishedFingerprints);
        }
        $this->lastPublishedAt = $now;
        return true;
    }
}
