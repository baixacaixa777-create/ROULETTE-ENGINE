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
        if ($botToken === '' || $chatId === '' || str_contains($botToken, "\n") || str_contains($botToken, "\r")
            || str_contains($chatId, "\n") || str_contains($chatId, "\r")) {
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
    public function publishHtml(string $html, array $inlineKeyboard = []): ?int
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
        return self::messageId($this->send($payload));
    }

    /** Uploads one local WebP sticker without exposing its contents in logs. */
    public function publishSticker(string $path): ?int
    {
        $size = @filesize($path);
        if (!is_int($size) || $size < 12 || $size > 512 * 1024) {
            throw new \RuntimeException('Telegram sticker is missing or has an invalid size.');
        }
        $contents = @file_get_contents($path);
        if (!is_string($contents) || strlen($contents) !== $size
            || substr($contents, 0, 4) !== 'RIFF' || substr($contents, 8, 4) !== 'WEBP') {
            throw new \RuntimeException('Telegram sticker is not a valid WebP file.');
        }
        return self::messageId($this->upload('sendSticker', 'sticker', 'sticker.webp', 'image/webp', $contents));
    }

    /** Publishes only a local PNG photo, without a caption or inline buttons. */
    public function publishPhoto(string $path): ?int
    {
        $size = @filesize($path);
        if (!is_int($size) || $size < 24 || $size > 10 * 1024 * 1024) {
            throw new \RuntimeException('Telegram photo is missing or has an invalid size.');
        }
        $contents = @file_get_contents($path);
        if (!is_string($contents) || strlen($contents) !== $size) {
            throw new \RuntimeException('Telegram photo could not be read.');
        }
        $image = @getimagesizefromstring($contents);
        if (!is_array($image) || ($image[2] ?? null) !== IMAGETYPE_PNG
            || ($image[0] ?? 0) < 1 || ($image[1] ?? 0) < 1
            || $image[0] + $image[1] > 10_000
            || max($image[0], $image[1]) > 20 * min($image[0], $image[1])) {
            throw new \RuntimeException('Telegram photo is not a valid PNG image.');
        }
        return self::messageId($this->upload('sendPhoto', 'photo', 'source-unavailable.png', 'image/png', $contents));
    }

    private function upload(string $method, string $field, string $filename, string $contentType, string $contents): array
    {
        $boundary = 'corvo-' . bin2hex(random_bytes(16));
        $body = '--' . $boundary . "\r\n"
            . "Content-Disposition: form-data; name=\"chat_id\"\r\n\r\n"
            . $this->chatId . "\r\n"
            . '--' . $boundary . "\r\n"
            . 'Content-Disposition: form-data; name="' . $field . '"; filename="' . $filename . '"' . "\r\n"
            . 'Content-Type: ' . $contentType . "\r\n\r\n"
            . $contents . "\r\n"
            . '--' . $boundary . "--\r\n";
        $response = $this->http->request('POST', $this->url($method), [
            'Accept' => 'application/json',
            'Content-Type' => 'multipart/form-data; boundary=' . $boundary,
        ], $body);
        return self::decodeResponse($response->body);
    }

    public function react(int $messageId, string $emoji): void
    {
        if ($messageId < 1 || $emoji === '' || strlen($emoji) > 64) {
            throw new \InvalidArgumentException('Telegram reaction is invalid.');
        }
        $this->send([
            'chat_id' => $this->chatId,
            'message_id' => $messageId,
            'reaction' => [['type' => 'emoji', 'emoji' => $emoji]],
        ], 'setMessageReaction');
    }

    public function deleteMessage(int $messageId): void
    {
        if ($messageId < 1) {
            throw new \InvalidArgumentException('Telegram message ID is invalid.');
        }
        $this->send(['chat_id' => $this->chatId, 'message_id' => $messageId], 'deleteMessage');
    }

    private function send(array $payload, string $method = 'sendMessage'): array
    {
        $response = $this->http->request('POST', $this->url($method), [
            'Accept' => 'application/json',
            'Content-Type' => 'application/json',
        ], json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        return self::decodeResponse($response->body);
    }

    private function url(string $method): string
    {
        if (getenv('COLLECTOR_E2E_MODE') === '1') {
            $e2eUrl = getenv('COLLECTOR_E2E_TELEGRAM_URL');
            if (is_string($e2eUrl) && $e2eUrl !== '') {
                return rtrim($e2eUrl, '/') . '/' . $method;
            }
        }
        return 'https://api.telegram.org/bot' . rawurlencode($this->botToken) . '/' . $method;
    }

    private static function decodeResponse(string $body): array
    {
        try {
            $response = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new \RuntimeException('Telegram returned invalid JSON.', 0, $exception);
        }
        if (!is_array($response) || ($response['ok'] ?? null) !== true) {
            throw new \RuntimeException('Telegram did not confirm the request.');
        }
        return $response;
    }

    private static function messageId(array $response): ?int
    {
        $id = $response['result']['message_id'] ?? null;
        return is_int($id) && $id > 0 ? $id : null;
    }
}
