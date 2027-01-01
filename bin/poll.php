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
use NadBot\Client\ShopApiClient;
use NadBot\Config\BotConfig;
use NadBot\Formatter\MessageFormatter;
use NadBot\Logging\BotLogger;
use NadBot\Poller\PaidOrderPoller;
use NadBot\State\StateStore;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\ParseMode;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

$once = in_array('--once', $argv, true);

Dotenv::createImmutable($root)->safeLoad();
BotLogger::boot($root . '/storage/logs');
$config = BotConfig::fromArray(array_merge(getenv(), $_ENV));

if ($config->botToken === '') {
    fwrite(STDERR, "ERROR: TELEGRAM_BOT_TOKEN is missing in .env\n");
    exit(1);
}

$store = StateStore::fromConfig($config);
$bot = new Nutgram($config->botToken);

do {
    foreach ($store->listShops(activeOnly: true) as $shop) {
        $shopKey = $shop['key'];
        $owners = $store->ownerUserIdsForShop($shopKey);
        if ($owners === []) {
            continue;
        }

        $api = new ShopApiClient($shop['api_base'], $shop['api_token']);
        $poller = new PaidOrderPoller($shopKey, $api, $store);

        try {
            $result = $poller->poll(static function (array $order) use ($bot, $owners, $shop): void {
                $orderId = (int) ($order['id'] ?? 0);
                $text = MessageFormatter::newPaidOrderAlert($shop['name'], $order);
                $keyboard = InlineKeyboardMarkup::make()->addRow(
                    InlineKeyboardButton::make('🧾 مشاهده جزئیات سفارش', callback_data: "order:{$orderId}"),
                    InlineKeyboardButton::make('🏠 منوی اصلی', callback_data: 'menu:home'),
                );
                foreach ($owners as $chatId) {
                    $bot->sendMessage(
                        text: $text,
                        chat_id: $chatId,
                        parse_mode: ParseMode::HTML,
                        reply_markup: $keyboard,
                    );
                }
            });

            if ($result['initialized_now']) {
                echo "[{$shopKey}] Initialized: marked {$result['seen_count']} existing paid order(s) as seen.\n";
            } elseif ($result['notified_count'] > 0) {
                echo "[{$shopKey}] Notified {$result['notified_count']} new paid order(s).\n";
            }
        } catch (\Throwable $e) {
            BotLogger::errors()->error('Poll error: ' . $e->getMessage(), [
                'shop_key'  => $shopKey,
                'exception' => get_class($e),
                'file'      => $e->getFile(),
                'line'      => $e->getLine(),
            ]);
            fwrite(STDERR, "[{$shopKey}] Poll error: {$e->getMessage()}\n");
        }
    }

    if (!$once) {
        sleep($config->pollIntervalSeconds);
    }
} while (!$once);
