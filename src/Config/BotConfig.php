<?php

declare(strict_types=1);

namespace NadBot\Config;

final class BotConfig
{
    public function __construct(
        public readonly string $botToken,
        public readonly string $webhookSecret,
        public readonly string $dbHost,
        public readonly int $dbPort,
        public readonly string $dbName,
        public readonly string $dbUser,
        public readonly string $dbPass,
        public readonly string $dbCharset,
        public readonly int $pollIntervalSeconds,
        public readonly int $confirmTtlSeconds,
    ) {}

    /**
     * @param array<string, mixed> $env
     */
    public static function fromArray(array $env): self
    {
        return new self(
            botToken: trim((string) ($env['TELEGRAM_BOT_TOKEN'] ?? '')),
            webhookSecret: trim((string) ($env['TELEGRAM_WEBHOOK_SECRET'] ?? '')),
            dbHost: trim((string) ($env['DB_HOST'] ?? 'localhost')),
            dbPort: max(1, (int) ($env['DB_PORT'] ?? 3306)),
            dbName: trim((string) ($env['DB_NAME'] ?? '')),
            dbUser: trim((string) ($env['DB_USER'] ?? '')),
            dbPass: (string) ($env['DB_PASS'] ?? ''),
            dbCharset: trim((string) ($env['DB_CHARSET'] ?? 'utf8mb4')) ?: 'utf8mb4',
            pollIntervalSeconds: max(5, (int) ($env['BOT_POLL_INTERVAL_SECONDS'] ?? 30)),
            confirmTtlSeconds: max(30, (int) ($env['BOT_CONFIRM_TTL_SECONDS'] ?? 300)),
        );
    }
}
