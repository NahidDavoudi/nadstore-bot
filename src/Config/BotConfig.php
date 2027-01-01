<?php

declare(strict_types=1);

namespace NadBot\Config;

final class BotConfig
{
    /**
     * @param array<int, string> $allowedUsers  telegram_user_id => shop_key
     * @param array<string, array{key: string, name: string, api_base: string, api_token: string}> $shops
     */
    public function __construct(
        public readonly string $botToken,
        public readonly string $webhookSecret,
        public readonly string $stateDbPath,
        public readonly int $pollIntervalSeconds,
        public readonly int $confirmTtlSeconds,
        public readonly array $allowedUsers,
        public readonly array $shops,
    ) {}

    /**
     * @param array<string, mixed> $env
     */
    public static function fromArray(array $env): self
    {
        $botToken = trim((string) ($env['TELEGRAM_BOT_TOKEN'] ?? ''));
        $webhookSecret = trim((string) ($env['TELEGRAM_WEBHOOK_SECRET'] ?? ''));
        $stateDbPath = trim((string) ($env['BOT_STATE_DB'] ?? 'storage/bot_state.sqlite'));
        $pollInterval = max(5, (int) ($env['BOT_POLL_INTERVAL_SECONDS'] ?? 30));
        $confirmTtl = max(30, (int) ($env['BOT_CONFIRM_TTL_SECONDS'] ?? 300));

        $shops = [];
        foreach ($env as $key => $value) {
            if (preg_match('/^SHOP_([A-Z0-9_]+)_API_BASE$/', (string) $key, $m) === 1) {
                $shopKey = strtolower($m[1]);
                $base = rtrim(trim((string) $value), '/');
                $token = trim((string) ($env["SHOP_{$m[1]}_API_TOKEN"] ?? ''));
                $name = trim((string) ($env["SHOP_{$m[1]}_NAME"] ?? $shopKey));
                if ($base !== '' && $token !== '') {
                    $shops[$shopKey] = [
                        'key' => $shopKey,
                        'name' => $name,
                        'api_base' => $base,
                        'api_token' => $token,
                    ];
                }
            }
        }

        $allowedUsers = [];
        $rawUsers = trim((string) ($env['TELEGRAM_ALLOWED_USERS_JSON'] ?? '{}'));
        $decoded = json_decode($rawUsers, true);
        if (is_array($decoded)) {
            foreach ($decoded as $tgUserId => $shopKey) {
                $idStr = trim((string) $tgUserId);
                $shop = strtolower(trim((string) $shopKey));
                if (ctype_digit($idStr) && $shop !== '' && isset($shops[$shop])) {
                    $allowedUsers[(int) $idStr] = $shop;
                }
            }
        }

        return new self(
            botToken: $botToken,
            webhookSecret: $webhookSecret,
            stateDbPath: $stateDbPath,
            pollIntervalSeconds: $pollInterval,
            confirmTtlSeconds: $confirmTtl,
            allowedUsers: $allowedUsers,
            shops: $shops,
        );
    }

    /**
     * @return array{key: string, name: string, api_base: string, api_token: string}|null
     */
    public function resolveShopForUser(int $telegramUserId): ?array
    {
        $shopKey = $this->allowedUsers[$telegramUserId] ?? null;
        if ($shopKey === null) {
            return null;
        }
        return $this->shops[$shopKey] ?? null;
    }

    /**
     * @return int[]
     */
    public function ownerUserIdsForShop(string $shopKey): array
    {
        $normalized = strtolower(trim($shopKey));
        $owners = [];
        foreach ($this->allowedUsers as $userId => $assignedShop) {
            if ($assignedShop === $normalized) {
                $owners[] = $userId;
            }
        }
        return $owners;
    }
}
