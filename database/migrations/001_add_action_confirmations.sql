-- =============================================================================
--  001: Add action_confirmations table
--  Stores single-use confirmation tokens for order status updates, tracking code
--  edits, and product active/inactive toggles (double-tap safe, shop-scoped).
--  Safe to re-run (idempotent via CREATE TABLE IF NOT EXISTS).
-- =============================================================================

SET NAMES utf8mb4;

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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
