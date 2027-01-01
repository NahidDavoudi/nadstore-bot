-- =============================================================================
--  NadStore Telegram Bot — MySQL Schema (phpMyAdmin ready)
-- =============================================================================
--  Import this file in phpMyAdmin into your bot database.
--  Note: telegram_user_id and update_id use BIGINT UNSIGNED (Telegram IDs exceed 32-bit INT).

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS `shops` (
    `shop_key`   VARCHAR(64)  NOT NULL,
    `name`       VARCHAR(150) NOT NULL,
    `api_base`   VARCHAR(255) NOT NULL,
    `api_token`  VARCHAR(255) NOT NULL,
    `is_active`  TINYINT(1)   NOT NULL DEFAULT 1,
    `created_at` BIGINT UNSIGNED NOT NULL,
    `updated_at` BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (`shop_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `allowed_users` (
    `telegram_user_id` BIGINT UNSIGNED NOT NULL,
    `shop_key`         VARCHAR(64)     NOT NULL,
    `created_at`       BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (`telegram_user_id`),
    KEY `idx_allowed_users_shop` (`shop_key`),
    CONSTRAINT `fk_allowed_users_shop`
        FOREIGN KEY (`shop_key`) REFERENCES `shops` (`shop_key`)
        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `processed_updates` (
    `update_id`    BIGINT UNSIGNED NOT NULL,
    `processed_at` BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (`update_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `shop_poll_state` (
    `shop_key`     VARCHAR(64)     NOT NULL,
    `initialized`  TINYINT(1)      NOT NULL DEFAULT 0,
    `last_paid_at` VARCHAR(32)     NULL DEFAULT NULL,
    `updated_at`   BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (`shop_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `notified_orders` (
    `shop_key`     VARCHAR(64)     NOT NULL,
    `order_id`     BIGINT UNSIGNED NOT NULL,
    `order_number` VARCHAR(64)     NULL DEFAULT NULL,
    `status`       VARCHAR(32)     NULL DEFAULT NULL,
    `notified_at`  BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (`shop_key`, `order_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `user_sessions` (
    `user_id`    BIGINT UNSIGNED NOT NULL,
    `shop_key`   VARCHAR(64)     NOT NULL,
    `state`      VARCHAR(64)     NOT NULL,
    `payload`    LONGTEXT        NOT NULL,
    `expires_at` BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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

-- -----------------------------------------------------------------------------
-- Example seed (run in phpMyAdmin SQL tab with your real service token):
-- -----------------------------------------------------------------------------
-- INSERT INTO `shops` (`shop_key`, `name`, `api_base`, `api_token`, `is_active`, `created_at`, `updated_at`)
-- VALUES ('meow', 'meow', 'https://nadstore.ir', 'PUT_YOUR_SERVICE_TOKEN_HERE', 1, UNIX_TIMESTAMP(), UNIX_TIMESTAMP())
-- ON DUPLICATE KEY UPDATE
--     `name` = VALUES(`name`),
--     `api_base` = VALUES(`api_base`),
--     `api_token` = VALUES(`api_token`),
--     `is_active` = VALUES(`is_active`),
--     `updated_at` = VALUES(`updated_at`);
--
-- INSERT INTO `allowed_users` (`telegram_user_id`, `shop_key`, `created_at`)
-- VALUES (7958508995, 'meow', UNIX_TIMESTAMP())
-- ON DUPLICATE KEY UPDATE
--     `shop_key` = VALUES(`shop_key`);
