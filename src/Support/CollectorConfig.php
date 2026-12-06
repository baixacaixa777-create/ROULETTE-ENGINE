<?php

declare(strict_types=1);

namespace RouletteEngine\Support;

use InvalidArgumentException;

final class CollectorConfig
{
    public function __construct(
        public readonly bool $enabled,
        public readonly string $apiUrl,
        public readonly string $tableId,
        public readonly int $intervalSeconds,
        public readonly int $timeoutSeconds,
        public readonly int $staleAfterSeconds,
        public readonly int $gapThresholdSeconds,
        public readonly string $supabaseUrl,
        public readonly string $serviceRoleKey,
    ) {
    }

    public static function fromEnvironment(): self
    {
        $enabledValue = strtolower(trim(getenv('COLLECTOR_ENABLED') ?: 'false'));
        if (!in_array($enabledValue, ['true', 'false', '1', '0', 'yes', 'no'], true)) {
            throw new InvalidArgumentException('COLLECTOR_ENABLED must be a boolean value.');
        }

        $config = new self(
            in_array($enabledValue, ['true', '1', 'yes'], true),
            self::env('ROULETTE_API_URL', 'https://data.spinlytics.workers.dev/proxy/svc-evolution-game-events/api/immersiveroulette?last=true'),
            self::env('ROULETTE_TABLE_ID', '7x0b1tgh7agmf6hv'),
            self::integerEnv('COLLECTOR_INTERVAL_SECONDS', 60, 60, 86_400),
            self::integerEnv('API_TIMEOUT_SECONDS', 10, 1, 120),
            self::integerEnv('COLLECTOR_STALE_AFTER_SECONDS', 180, 30, 86_400),
            self::integerEnv('COLLECTOR_GAP_THRESHOLD_SECONDS', 90, 30, 86_400),
            trim(getenv('SUPABASE_URL') ?: ''),
            trim(getenv('SUPABASE_SERVICE_ROLE_KEY') ?: ''),
        );

        self::assertHttpsUrl($config->apiUrl, 'ROULETTE_API_URL');
        if ($config->tableId === '') {
            throw new InvalidArgumentException('ROULETTE_TABLE_ID cannot be empty.');
        }

        if ($config->enabled) {
            self::assertHttpsUrl($config->supabaseUrl, 'SUPABASE_URL');
            $supabaseParts = parse_url($config->supabaseUrl);
            if (isset($supabaseParts['query']) || isset($supabaseParts['fragment'])) {
                throw new InvalidArgumentException('SUPABASE_URL must not include a query or fragment.');
            }
            if ($config->serviceRoleKey === '') {
                throw new InvalidArgumentException('SUPABASE_SERVICE_ROLE_KEY is required when the collector is enabled.');
            }
        }

        return $config;
    }

    private static function env(string $name, string $default): string
    {
        $value = getenv($name);
        return $value === false || trim($value) === '' ? $default : trim($value);
    }

    private static function integerEnv(string $name, int $default, int $minimum, int $maximum): int
    {
        $value = getenv($name);
        if ($value === false || trim($value) === '') {
            return $default;
        }

        $parsed = filter_var($value, FILTER_VALIDATE_INT);
        if ($parsed === false || $parsed < $minimum || $parsed > $maximum) {
            throw new InvalidArgumentException($name . ' is outside the permitted range.');
        }

        return $parsed;
    }

    private static function assertHttpsUrl(string $url, string $name): void
    {
        $parts = parse_url($url);
        if (
            filter_var($url, FILTER_VALIDATE_URL) === false
            || !is_array($parts)
            || strtolower($parts['scheme'] ?? '') !== 'https'
            || empty($parts['host'])
            || isset($parts['user'])
            || isset($parts['pass'])
        ) {
            throw new InvalidArgumentException($name . ' must be a valid HTTPS URL.');
        }
    }
}
