<?php

declare(strict_types=1);

namespace NadBot\State;

use PDO;

final class StateStore
{
    private PDO $pdo;

    public function __construct(string $dbPath = ':memory:')
    {
        if ($dbPath !== ':memory:') {
            $dir = dirname($dbPath);
            if (!is_dir($dir)) {
                mkdir($dir, 0775, true);
            }
        }

        $this->pdo = new PDO('sqlite:' . $dbPath, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $this->pdo->exec('PRAGMA journal_mode = WAL;');
        $this->migrate();
    }

    private function migrate(): void
    {
        $this->pdo->exec('
            CREATE TABLE IF NOT EXISTS processed_updates (
                update_id INTEGER PRIMARY KEY,
                processed_at INTEGER NOT NULL
            );

            CREATE TABLE IF NOT EXISTS shop_poll_state (
                shop_key TEXT PRIMARY KEY,
                initialized INTEGER NOT NULL DEFAULT 0,
                last_paid_at TEXT,
                updated_at INTEGER NOT NULL
            );

            CREATE TABLE IF NOT EXISTS notified_orders (
                shop_key TEXT NOT NULL,
                order_id INTEGER NOT NULL,
                order_number TEXT,
                status TEXT,
                notified_at INTEGER NOT NULL,
                PRIMARY KEY (shop_key, order_id)
            );

            CREATE TABLE IF NOT EXISTS pending_confirmations (
                token TEXT PRIMARY KEY,
                shop_key TEXT NOT NULL,
                user_id INTEGER NOT NULL,
                variant_id INTEGER NOT NULL,
                product_name TEXT NOT NULL,
                variant_label TEXT NOT NULL,
                expected_quantity INTEGER NOT NULL,
                new_quantity INTEGER NOT NULL,
                expires_at INTEGER NOT NULL,
                consumed_at INTEGER
            );

            CREATE TABLE IF NOT EXISTS user_sessions (
                user_id INTEGER PRIMARY KEY,
                shop_key TEXT NOT NULL,
                state TEXT NOT NULL,
                payload TEXT NOT NULL,
                expires_at INTEGER NOT NULL
            );
        ');
    }

    /**
     * Atomically record a Telegram update_id.
     * Returns true if this is the first time seeing it, false if it is a duplicate retry.
     */
    public function markUpdateProcessed(int $updateId, ?int $now = null): bool
    {
        $stmt = $this->pdo->prepare(
            'INSERT OR IGNORE INTO processed_updates (update_id, processed_at) VALUES (?, ?)'
        );
        $stmt->execute([$updateId, $now ?? time()]);
        return $stmt->rowCount() === 1;
    }

    /**
     * @return array{shop_key: string, initialized: int, last_paid_at: ?string, updated_at: int}
     */
    public function getPollState(string $shopKey): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM shop_poll_state WHERE shop_key = ? LIMIT 1');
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
            INSERT INTO shop_poll_state (shop_key, initialized, last_paid_at, updated_at)
            VALUES (?, ?, ?, ?)
            ON CONFLICT(shop_key) DO UPDATE SET
                initialized = excluded.initialized,
                last_paid_at = excluded.last_paid_at,
                updated_at = excluded.updated_at
        ');
        $stmt->execute([$shopKey, $initialized ? 1 : 0, $lastPaidAt, $now ?? time()]);
    }

    public function isOrderNotified(string $shopKey, int $orderId): bool
    {
        $stmt = $this->pdo->prepare('SELECT 1 FROM notified_orders WHERE shop_key = ? AND order_id = ? LIMIT 1');
        $stmt->execute([$shopKey, $orderId]);
        return (bool) $stmt->fetchColumn();
    }

    public function markOrderNotified(string $shopKey, int $orderId, string $orderNumber, string $status, ?int $now = null): bool
    {
        $stmt = $this->pdo->prepare(
            'INSERT OR IGNORE INTO notified_orders (shop_key, order_id, order_number, status, notified_at) VALUES (?, ?, ?, ?, ?)'
        );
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
            INSERT INTO pending_confirmations
                (token, shop_key, user_id, variant_id, product_name, variant_label, expected_quantity, new_quantity, expires_at, consumed_at)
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
                UPDATE pending_confirmations
                SET consumed_at = ?
                WHERE token = ?
                  AND user_id = ?
                  AND shop_key = ?
                  AND consumed_at IS NULL
                  AND expires_at >= ?
            ');
            $update->execute([$ts, $token, $userId, $shopKey, $ts]);

            if ($update->rowCount() !== 1) {
                $this->pdo->rollBack();
                return null;
            }

            $select = $this->pdo->prepare('SELECT * FROM pending_confirmations WHERE token = ? LIMIT 1');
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
    public function setSession(int $userId, string $shopKey, string $state, array $payload, int $ttlSeconds = 300, ?int $now = null): void
    {
        $ts = $now ?? time();
        $stmt = $this->pdo->prepare('
            INSERT INTO user_sessions (user_id, shop_key, state, payload, expires_at)
            VALUES (?, ?, ?, ?, ?)
            ON CONFLICT(user_id) DO UPDATE SET
                shop_key = excluded.shop_key,
                state = excluded.state,
                payload = excluded.payload,
                expires_at = excluded.expires_at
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
            'SELECT shop_key, state, payload FROM user_sessions WHERE user_id = ? AND shop_key = ? AND expires_at >= ? LIMIT 1'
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
        $this->pdo->prepare('DELETE FROM user_sessions WHERE user_id = ?')->execute([$userId]);
    }
}
