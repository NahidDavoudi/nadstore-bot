#!/usr/bin/env php
<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

$root = '..';
require_once '../vendor/autoload.php';

use Dotenv\Dotenv;
use NadBot\Config\BotConfig;
use NadBot\State\StateStore;

Dotenv::createImmutable($root)->safeLoad();
$config = BotConfig::fromArray(array_merge(getenv(), $_ENV));
$store = new StateStore($root . '/' . ltrim($config->stateDbPath, '/\\'));

$cmd = $argv[1] ?? '';

try {
    switch ($cmd) {
        case 'shop:add':
            if (count($argv) < 6) {
                fwrite(STDERR, "Usage: php manage.php shop:add <shop_key> <name> <api_base> <api_token>\n");
                exit(1);
            }
            $store->upsertShop($argv[2], $argv[3], $argv[4], $argv[5], true);
            echo "Saved shop '{$argv[2]}' ({$argv[4]}).\n";
            break;

        case 'shop:enable':
        case 'shop:disable':
            if (!isset($argv[2])) {
                fwrite(STDERR, "Usage: php manage.php {$cmd} <shop_key>\n");
                exit(1);
            }
            $ok = $store->setShopActive($argv[2], $cmd === 'shop:enable');
            echo $ok ? "Updated shop '{$argv[2]}'.\n" : "Shop '{$argv[2]}' not found.\n";
            exit($ok ? 0 : 1);

        case 'shop:list':
            $shops = $store->listShops();
            if ($shops === []) {
                echo "No shops registered.\n";
                break;
            }
            foreach ($shops as $s) {
                $status = $s['is_active'] === 1 ? 'active' : 'disabled';
                $tokenLen = strlen($s['api_token']);
                echo "- {$s['key']} | {$s['name']} | {$s['api_base']} | {$status} | token_len={$tokenLen}\n";
            }
            break;

        case 'user:add':
            if (count($argv) < 4 || !ctype_digit($argv[2])) {
                fwrite(STDERR, "Usage: php manage.php user:add <telegram_user_id> <shop_key>\n");
                exit(1);
            }
            $store->setAllowedUser((int) $argv[2], $argv[3]);
            echo "Allowed user {$argv[2]} -> shop '{$argv[3]}'.\n";
            break;

        case 'user:remove':
            if (!isset($argv[2]) || !ctype_digit($argv[2])) {
                fwrite(STDERR, "Usage: php manage.php user:remove <telegram_user_id>\n");
                exit(1);
            }
            $ok = $store->removeAllowedUser((int) $argv[2]);
            echo $ok ? "Removed user {$argv[2]}.\n" : "User {$argv[2]} not found.\n";
            exit($ok ? 0 : 1);

        case 'user:list':
            $users = $store->listAllowedUsers();
            if ($users === []) {
                echo "No allowed users registered.\n";
                break;
            }
            foreach ($users as $u) {
                $status = $u['shop_is_active'] === 1 ? 'active' : 'shop_disabled';
                echo "- {$u['telegram_user_id']} -> {$u['shop_key']} ({$status})\n";
            }
            break;

        default:
            fwrite(STDERR, "Commands:\n");
            fwrite(STDERR, "  php manage.php shop:add <shop_key> <name> <api_base> <api_token>\n");
            fwrite(STDERR, "  php manage.php shop:enable <shop_key>\n");
            fwrite(STDERR, "  php manage.php shop:disable <shop_key>\n");
            fwrite(STDERR, "  php manage.php shop:list\n");
            fwrite(STDERR, "  php manage.php user:add <telegram_user_id> <shop_key>\n");
            fwrite(STDERR, "  php manage.php user:remove <telegram_user_id>\n");
            fwrite(STDERR, "  php manage.php user:list\n");
            exit(1);
    }
} catch (\Throwable $e) {
    fwrite(STDERR, 'ERROR: ' . $e->getMessage() . "\n");
    exit(1);
}
