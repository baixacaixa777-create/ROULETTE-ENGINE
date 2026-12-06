<?php

declare(strict_types=1);

namespace RouletteEngine\Support;

final class Logger
{
    /** @param array<string, scalar|null> $context */
    public static function log(string $level, string $message, array $context = []): void
    {
        $record = [
            'timestamp' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))
                ->format('Y-m-d\TH:i:s.u\Z'),
            'level' => $level,
            'message' => $message,
            'context' => (object) $context,
        ];

        $line = json_encode($record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($line === false) {
            $line = '{"level":"error","message":"Failed to encode log record"}';
        }

        $stream = in_array($level, ['error', 'critical', 'alert', 'emergency'], true)
            ? 'php://stderr'
            : 'php://stdout';
        $output = fopen($stream, 'wb');
        if ($output !== false) {
            fwrite($output, $line . PHP_EOL);
            fclose($output);
        }
    }
}
