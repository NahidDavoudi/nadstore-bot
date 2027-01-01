<?php

declare(strict_types=1);

namespace NadBot\Config;

final class BotConfig
{
    public function __construct(
        public readonly string $botToken,
        public readonly string $webhookSecret,
        public readonly string $stateDbPath,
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
            stateDbPath: trim((string) ($env['BOT_STATE_DB'] ?? 'storage/bot_state.sqlite')),
            pollIntervalSeconds: max(5, (int) ($env['BOT_POLL_INTERVAL_SECONDS'] ?? 30)),
            confirmTtlSeconds: max(30, (int) ($env['BOT_CONFIRM_TTL_SECONDS'] ?? 300)),
        );
    }
}
