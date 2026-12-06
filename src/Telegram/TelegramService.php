<?php

declare(strict_types=1);

namespace RouletteEngine\Telegram;

use RouletteEngine\Infrastructure\Http\RetryingHttpClient;

final class TelegramService
{
    public function __construct(
        private readonly RetryingHttpClient $http,
        private readonly string $botToken,
        private readonly string $chatId,
    ) {
        if ($botToken === '' || $chatId === '' || str_contains($botToken, "\n") || str_contains($botToken, "\r")) {
            throw new \InvalidArgumentException('Telegram credentials are incomplete or invalid.');
        }
    }

    /** Publishes a descriptive report only; never sends betting instructions. */
    public function publishReport(string $report): void
    {
        $text = trim($report);
        if ($text === '' || strlen($text) > 3500) {
            throw new \InvalidArgumentException('Telegram report must contain 1-3500 bytes.');
        }
        $url = 'https://api.telegram.org/bot' . rawurlencode($this->botToken) . '/sendMessage';
        $this->http->request('POST', $url, [
            'Accept' => 'application/json',
            'Content-Type' => 'application/json',
        ], json_encode([
            'chat_id' => $this->chatId,
            'text' => $text,
            'disable_web_page_preview' => true,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }
}
