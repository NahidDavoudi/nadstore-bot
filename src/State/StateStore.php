<?php

declare(strict_types=1);

namespace NadBot\State;

use NadBot\Config\BotConfig;
use PDO;

final class StateStore
{
    public function __construct(
        private readonly PDO $pdo,
        bool $autoMigrate = true,
    ) {
        if ($autoMigrate) {
            $this->migrate();
        }
    }

    public static function fromConfig(BotConfig $config, bool $autoMigrate = true): self
    {
        if ($config->dbName === '' || $config->dbUser === '') {
            throw new \RuntimeException('DB_NAME and DB_USER must be configured in .env');
        }

        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=%s',
            $config->dbHost,
            $config->dbPort,
            $config->dbName,
            $config->dbCharset
        );

        $pdo = new PDO($dsn, $config->dbUser, $config->dbPass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);

        return new self($pdo, $autoMigrate);
    }

    public function migrate(): void
    {
        $this->pdo->exec("
            CREATE TABLE IF NOT EXISTS `shops` (
                `shop_key`   VARCHAR(64)  NOT NULL,
                `name`       VARCHAR(150) NOT NULL,
                `api_base`   VARCHAR(255) NOT NULL,
                `api_token`  VARCHAR(255) NOT NULL,
                `is_active`  TINYINT(1)   NOT NULL DEFAULT 1,
                `created_at` BIGINT UNSIGNED NOT NULL,
                `updated_at` BIGINT UNSIGNED NOT NULL,
                PRIMARY KEY (`shop_key`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $this->pdo->exec("
            CREATE TABLE IF NOT EXISTS `allowed_users` (
                `telegram_user_id` BIGINT UNSIGNED NOT NULL,
                `shop_key`         VARCHAR(64)     NOT NULL,
                `created_at`       BIGINT UNSIGNED NOT NULL,
                PRIMARY KEY (`telegram_user_id`),
                KEY `idx_allowed_users_shop` (`shop_key`),
                CONSTRAINT `fk_allowed_users_shop`
                    FOREIGN KEY (`shop_key`) REFERENCES `shops` (`shop_key`)
                    ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $this->pdo->exec("
            CREATE TABLE IF NOT EXISTS `processed_updates` (
                `update_id`    BIGINT UNSIGNED NOT NULL,
                `processed_at` BIGINT UNSIGNED NOT NULL,
                PRIMARY KEY (`update_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $this->pdo->exec("
            CREATE TABLE IF NOT EXISTS `shop_poll_state` (
                `shop_key`     VARCHAR(64)     NOT NULL,
                `initialized`  TINYINT(1)      NOT NULL DEFAULT 0,
                `last_paid_at` VARCHAR(32)     NULL DEFAULT NULL,
                `updated_at`   BIGINT UNSIGNED NOT NULL,
                PRIMARY KEY (`shop_key`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $this->pdo->exec("
            CREATE TABLE IF NOT EXISTS `notified_orders` (
                `shop_key`     VARCHAR(64)     NOT NULL,
                `order_id`     BIGINT UNSIGNED NOT NULL,
                `order_number` VARCHAR(64)     NULL DEFAULT NULL,
                `status`       VARCHAR(32)     NULL DEFAULT NULL,
                `notified_at`  BIGINT UNSIGNED NOT NULL,
                PRIMARY KEY (`shop_key`, `order_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $this->pdo->exec("
            CREATE TABLE IF NOT EXISTS `pending_confirmations` (
                `token`             VARCHAR(64)     NOT NULL,
                `shop_key`          VARCHAR(64)     NOT NULL,
                `user_id`           BIGINT UNSIGNED NOT NULL,
                `variant_id`        BIGINT UNSIGNED NOT NULL,
                `product_name`      VARCHAR(255)    NOT NULL,
                `variant_label`     VARCHAR(255)    NOT NULL,
                `expected_quantity` INT             NOT NULL,
                `new_quantity`      INT             NOT NULL,
                `expires_at`        BIGINT UNSIGNED NOT NULL,
                `consumed_at`       BIGINT UNSIGNED NULL DEFAULT NULL,
                PRIMARY KEY (`token`),
                KEY `idx_pending_confirm_user_shop` (`user_id`, `shop_key`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $this->pdo->exec("
            CREATE TABLE IF NOT EXISTS `user_sessions` (
                `user_id`    BIGINT UNSIGNED NOT NULL,
                `shop_key`   VARCHAR(64)     NOT NULL,
                `state`      VARCHAR(64)     NOT NULL,
                `payload`    LONGTEXT        NOT NULL,
                `expires_at` BIGINT UNSIGNED NOT NULL,
                PRIMARY KEY (`user_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $this->pdo->exec("
            CREATE TABLE IF NOT EXISTS `action_confirmations` (
                `token`       VARCHAR(64)     NOT NULL,
                `shop_key`    VARCHAR(64)     NOT NULL,
                `user_id`     BIGINT UNSIGNED NOT NULL,
                `action_type` VARCHAR(64)     NOT NULL,
                `payload`     LONGTEXT        NOT NULL,
                `expires_at`  BIGINT UNSIGNED NOT NULL,
                `consumed_at` BIGINT UNSIGNED NULL DEFAULT NULL,
                PRIMARY KEY (`token`),
                KEY `idx_action_confirm_user_shop` (`user_id`, `shop_key`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
    }

    /**
     * Atomically record a Telegram update_id.
     * Returns true if this is the first time seeing it, false if it is a duplicate retry.
     */
    public function markUpdateProcessed(int $updateId, ?int $now = null): bool
    {
        $stmt = $this->pdo->prepare(
            'INSERT IGNORE INTO `processed_updates` (`update_id`, `processed_at`) VALUES (?, ?)'
        );
        $stmt->execute([$updateId, $now ?? time()]);
        return $stmt->rowCount() === 1;
    }

    /**
     * @return array{shop_key: string, initialized: int, last_paid_at: ?string, updated_at: int}
     */
    public function getPollState(string $shopKey): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM `shop_poll_state` WHERE `shop_key` = ? LIMIT 1');
        $stmt->execute([$shopKey]);
        $row = $stmt->fetch();
        if ($row) {
            return [
                'shop_key' => (string) $row['shop_key'],
                'initialized' => (int) $row['initialized'],
                'last_paid_at' => $row['last_paid_at'] !== null ? (string) $row['last_paid_at'] : null,
                'updated_at' => (int) $row['updated_at'],
            ];
        }
        return [
            'shop_key' => $shopKey,
            'initialized' => 0,
            'last_paid_at' => null,
            'updated_at' => 0,
        ];
    }

    public function savePollState(string $shopKey, bool $initialized, ?string $lastPaidAt, ?int $now = null): void
    {
        $stmt = $this->pdo->prepare('
            INSERT INTO `shop_poll_state` (`shop_key`, `initialized`, `last_paid_at`, `updated_at`)
            VALUES (?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                `initialized` = VALUES(`initialized`),
                `last_paid_at` = VALUES(`last_paid_at`),
                `updated_at` = VALUES(`updated_at`)
        ');
        $stmt->execute([$shopKey, $initialized ? 1 : 0, $lastPaidAt, $now ?? time()]);
    }

    public function isOrderNotified(string $shopKey, int $orderId): bool
    {
        $stmt = $this->pdo->prepare(
            'SELECT 1 FROM `notified_orders` WHERE `shop_key` = ? AND `order_id` = ? LIMIT 1'
        );
        $stmt->execute([$shopKey, $orderId]);
        return (bool) $stmt->fetchColumn();
    }

    public function markOrderNotified(
        string $shopKey,
        int $orderId,
        string $orderNumber,
        string $status,
        ?int $now = null,
    ): bool {
        $stmt = $this->pdo->prepare('
            INSERT IGNORE INTO `notified_orders` (`shop_key`, `order_id`, `order_number`, `status`, `notified_at`)
            VALUES (?, ?, ?, ?, ?)
        ');
        $stmt->execute([$shopKey, $orderId, $orderNumber, $status, $now ?? time()]);
        return $stmt->rowCount() === 1;
    }

    public function createConfirmation(
        string $shopKey,
        int $userId,
        int $variantId,
        string $productName,
        string $variantLabel,
        int $expectedQuantity,
        int $newQuantity,
        int $ttlSeconds = 300,
        ?int $now = null,
    ): string {
        $token = bin2hex(random_bytes(8));
        $ts = $now ?? time();
        $stmt = $this->pdo->prepare('
            INSERT INTO `pending_confirmations`
                (`token`, `shop_key`, `user_id`, `variant_id`, `product_name`, `variant_label`, `expected_quantity`, `new_quantity`, `expires_at`, `consumed_at`)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NULL)
        ');
        $stmt->execute([
            $token,
            $shopKey,
            $userId,
            $variantId,
            $productName,
            $variantLabel,
            $expectedQuantity,
            $newQuantity,
            $ts + $ttlSeconds,
        ]);
        return $token;
    }

    /**
     * Atomically consume a confirmation token.
     * Enforces single-use, user ownership, shop binding, and expiration.
     *
     * @return array<string, mixed>|null
     */
    public function consumeConfirmation(string $token, int $userId, string $shopKey, ?int $now = null): ?array
    {
        $ts = $now ?? time();
        $this->pdo->beginTransaction();
        try {
            $update = $this->pdo->prepare('
                UPDATE `pending_confirmations`
                SET `consumed_at` = ?
                WHERE `token` = ?
                  AND `user_id` = ?
                  AND `shop_key` = ?
                  AND `consumed_at` IS NULL
                  AND `expires_at` >= ?
            ');
            $update->execute([$ts, $token, $userId, $shopKey, $ts]);

            if ($update->rowCount() !== 1) {
                $this->pdo->rollBack();
                return null;
            }

            $select = $this->pdo->prepare('SELECT * FROM `pending_confirmations` WHERE `token` = ? LIMIT 1');
            $select->execute([$token]);
            $row = $select->fetch();
            $this->pdo->commit();
            return $row ?: null;
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function setSession(
        int $userId,
        string $shopKey,
        string $state,
        array $payload,
        int $ttlSeconds = 300,
        ?int $now = null,
    ): void {
        $ts = $now ?? time();
        $stmt = $this->pdo->prepare('
            INSERT INTO `user_sessions` (`user_id`, `shop_key`, `state`, `payload`, `expires_at`)
            VALUES (?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                `shop_key` = VALUES(`shop_key`),
                `state` = VALUES(`state`),
                `payload` = VALUES(`payload`),
                `expires_at` = VALUES(`expires_at`)
        ');
        $stmt->execute([
            $userId,
            $shopKey,
            $state,
            json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            $ts + $ttlSeconds,
        ]);
    }

    /**
     * @return array{shop_key: string, state: string, payload: array<string, mixed>}|null
     */
    public function getSession(int $userId, string $shopKey, ?int $now = null): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT `shop_key`, `state`, `payload` FROM `user_sessions` WHERE `user_id` = ? AND `shop_key` = ? AND `expires_at` >= ? LIMIT 1'
        );
        $stmt->execute([$userId, $shopKey, $now ?? time()]);
        $row = $stmt->fetch();
        if (!$row) {
            return null;
        }
        $payload = json_decode((string) $row['payload'], true);
        return [
            'shop_key' => (string) $row['shop_key'],
            'state' => (string) $row['state'],
            'payload' => is_array($payload) ? $payload : [],
        ];
    }

    public function clearSession(int $userId): void
    {
        $this->pdo->prepare('DELETE FROM `user_sessions` WHERE `user_id` = ?')->execute([$userId]);
    }

    /**
     * Create a generic single-use confirmation token (for order status updates, product toggles, etc.).
     *
     * @param array<string, mixed> $payload
     */
    public function createActionConfirmation(
        string $shopKey,
        int $userId,
        string $actionType,
        array $payload,
        int $ttlSeconds = 300,
        ?int $now = null,
    ): string {
        $token = bin2hex(random_bytes(8));
        $ts = $now ?? time();
        $stmt = $this->pdo->prepare('
            INSERT INTO `action_confirmations`
                (`token`, `shop_key`, `user_id`, `action_type`, `payload`, `expires_at`, `consumed_at`)
            VALUES (?, ?, ?, ?, ?, ?, NULL)
        ');
        $stmt->execute([
            $token,
            $shopKey,
            $userId,
            $actionType,
            json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            $ts + $ttlSeconds,
        ]);
        return $token;
    }

    /**
     * Atomically consume a generic action confirmation token.
     *
     * @return array{action_type: string, payload: array<string, mixed>}|null
     */
    public function consumeActionConfirmation(string $token, int $userId, string $shopKey, ?int $now = null): ?array
    {
        $ts = $now ?? time();
        $this->pdo->beginTransaction();
        try {
            $update = $this->pdo->prepare('
                UPDATE `action_confirmations`
                SET `consumed_at` = ?
                WHERE `token` = ?
                  AND `user_id` = ?
                  AND `shop_key` = ?
                  AND `consumed_at` IS NULL
                  AND `expires_at` >= ?
            ');
            $update->execute([$ts, $token, $userId, $shopKey, $ts]);

            if ($update->rowCount() !== 1) {
                $this->pdo->rollBack();
                return null;
            }

            $select = $this->pdo->prepare('SELECT `action_type`, `payload` FROM `action_confirmations` WHERE `token` = ? LIMIT 1');
            $select->execute([$token]);
            $row = $select->fetch();
            $this->pdo->commit();
            if (!$row) {
                return null;
            }
            $payload = json_decode((string) $row['payload'], true);
            return [
                'action_type' => (string) $row['action_type'],
                'payload' => is_array($payload) ? $payload : [],
            ];
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    // ── Shops & Allow-list (MySQL settings) ──────────────────────────────────

    public function upsertShop(
        string $shopKey,
        string $name,
        string $apiBase,
        string $apiToken,
        bool $isActive = true,
        ?int $now = null,
    ): void {
        $key = strtolower(trim($shopKey));
        $base = rtrim(trim($apiBase), '/');
        $token = trim($apiToken);
        $label = trim($name);

        if ($key === '' || !preg_match('/^[a-z0-9_]+$/', $key)) {
            throw new \InvalidArgumentException('shop_key must contain only lowercase letters, digits, or underscore.');
        }
        if ($base === '' || $token === '') {
            throw new \InvalidArgumentException('api_base and api_token are required.');
        }
        $ts = $now ?? time();

        $stmt = $this->pdo->prepare('
            INSERT INTO `shops` (`shop_key`, `name`, `api_base`, `api_token`, `is_active`, `created_at`, `updated_at`)
            VALUES (?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                `name` = VALUES(`name`),
                `api_base` = VALUES(`api_base`),
                `api_token` = VALUES(`api_token`),
                `is_active` = VALUES(`is_active`),
                `updated_at` = VALUES(`updated_at`)
        ');
        $stmt->execute([$key, $label !== '' ? $label : $key, $base, $token, $isActive ? 1 : 0, $ts, $ts]);
    }

    public function setShopActive(string $shopKey, bool $isActive, ?int $now = null): bool
    {
        $key = strtolower(trim($shopKey));
        $stmt = $this->pdo->prepare('UPDATE `shops` SET `is_active` = ?, `updated_at` = ? WHERE `shop_key` = ?');
        $stmt->execute([$isActive ? 1 : 0, $now ?? time(), $key]);
        return $stmt->rowCount() > 0;
    }

    /**
     * @return array<int, array{key: string, name: string, api_base: string, api_token: string, is_active: int}>
     */
    public function listShops(bool $activeOnly = false): array
    {
        $sql = $activeOnly
            ? 'SELECT `shop_key`, `name`, `api_base`, `api_token`, `is_active` FROM `shops` WHERE `is_active` = 1 ORDER BY `shop_key` ASC'
            : 'SELECT `shop_key`, `name`, `api_base`, `api_token`, `is_active` FROM `shops` ORDER BY `shop_key` ASC';
        $rows = $this->pdo->query($sql)->fetchAll();
        return array_map(static fn(array $r): array => [
            'key' => (string) $r['shop_key'],
            'name' => (string) $r['name'],
            'api_base' => (string) $r['api_base'],
            'api_token' => (string) $r['api_token'],
            'is_active' => (int) $r['is_active'],
        ], $rows);
    }

    public function setAllowedUser(int $telegramUserId, string $shopKey, ?int $now = null): void
    {
        $key = strtolower(trim($shopKey));
        if ($telegramUserId <= 0) {
            throw new \InvalidArgumentException('telegram_user_id must be a positive integer.');
        }

        $exists = $this->pdo->prepare('SELECT 1 FROM `shops` WHERE `shop_key` = ? LIMIT 1');
        $exists->execute([$key]);
        if (!$exists->fetchColumn()) {
            throw new \InvalidArgumentException("Shop '{$key}' does not exist.");
        }

        $stmt = $this->pdo->prepare('
            INSERT INTO `allowed_users` (`telegram_user_id`, `shop_key`, `created_at`)
            VALUES (?, ?, ?)
            ON DUPLICATE KEY UPDATE
                `shop_key` = VALUES(`shop_key`)
        ');
        $stmt->execute([$telegramUserId, $key, $now ?? time()]);
    }

    public function removeAllowedUser(int $telegramUserId): bool
    {
        $stmt = $this->pdo->prepare('DELETE FROM `allowed_users` WHERE `telegram_user_id` = ?');
        $stmt->execute([$telegramUserId]);
        return $stmt->rowCount() > 0;
    }

    /**
     * Resolve the single active shop bound to a Telegram user ID.
     *
     * @return array{key: string, name: string, api_base: string, api_token: string}|null
     */
    public function resolveShopForUser(int $telegramUserId): ?array
    {
        $stmt = $this->pdo->prepare('
            SELECT s.`shop_key`, s.`name`, s.`api_base`, s.`api_token`
            FROM `allowed_users` u
            JOIN `shops` s ON s.`shop_key` = u.`shop_key`
            WHERE u.`telegram_user_id` = ? AND s.`is_active` = 1
            LIMIT 1
        ');
        $stmt->execute([$telegramUserId]);
        $row = $stmt->fetch();
        if (!$row) {
            return null;
        }
        return [
            'key' => (string) $row['shop_key'],
            'name' => (string) $row['name'],
            'api_base' => (string) $row['api_base'],
            'api_token' => (string) $row['api_token'],
        ];
    }

    /**
     * @return int[]
     */
    public function ownerUserIdsForShop(string $shopKey): array
    {
        $key = strtolower(trim($shopKey));
        $stmt = $this->pdo->prepare('
            SELECT u.`telegram_user_id`
            FROM `allowed_users` u
            JOIN `shops` s ON s.`shop_key` = u.`shop_key`
            WHERE u.`shop_key` = ? AND s.`is_active` = 1
            ORDER BY u.`telegram_user_id` ASC
        ');
        $stmt->execute([$key]);
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * @return array<int, array{telegram_user_id: int, shop_key: string, shop_is_active: int}>
     */
    public function listAllowedUsers(): array
    {
        $rows = $this->pdo->query('
            SELECT u.`telegram_user_id`, u.`shop_key`, s.`is_active` AS `shop_is_active`
            FROM `allowed_users` u
            JOIN `shops` s ON s.`shop_key` = u.`shop_key`
            ORDER BY u.`shop_key` ASC, u.`telegram_user_id` ASC
        ')->fetchAll();
        return array_map(static fn(array $r): array => [
            'telegram_user_id' => (int) $r['telegram_user_id'],
            'shop_key' => (string) $r['shop_key'],
            'shop_is_active' => (int) $r['shop_is_active'],
        ], $rows);
    }
}
