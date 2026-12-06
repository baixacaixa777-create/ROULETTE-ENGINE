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
        $this->send([
            'chat_id' => $this->chatId,
            'text' => $text,
            'disable_web_page_preview' => true,
        ]);
    }

    /** Publishes a formatted Portuguese message and optional inline URL buttons. */
    public function publishHtml(string $html, array $inlineKeyboard = []): void
    {
        $text = trim($html);
        if ($text === '' || strlen($text) > 3500) {
            throw new \InvalidArgumentException('Telegram HTML message must contain 1-3500 bytes.');
        }
        $payload = [
            'chat_id' => $this->chatId,
            'text' => $text,
            'parse_mode' => 'HTML',
            'disable_web_page_preview' => true,
        ];
        if ($inlineKeyboard !== []) {
            $payload['reply_markup'] = ['inline_keyboard' => $inlineKeyboard['inline_keyboard'] ?? $inlineKeyboard];
        }
        $this->send($payload);
    }

    private function send(array $payload): void
    {
        $url = 'https://api.telegram.org/bot' . rawurlencode($this->botToken) . '/sendMessage';
        $this->http->request('POST', $url, [
            'Accept' => 'application/json',
            'Content-Type' => 'application/json',
        ], json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }
}
