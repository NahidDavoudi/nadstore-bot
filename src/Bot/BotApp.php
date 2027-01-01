<?php

declare(strict_types=1);

namespace NadBot\Bot;

use NadBot\Client\ApiException;
use NadBot\Client\ShopApiClient;
use NadBot\Config\BotConfig;
use NadBot\Formatter\MessageFormatter;
use NadBot\Logging\BotLogger;
use NadBot\State\StateStore;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\RunningMode\Webhook;
use SergiX44\Nutgram\Telegram\Properties\ParseMode;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

final class BotApp
{
    private const ORDERS_PER_PAGE = 8;

    public static function create(BotConfig $config, StateStore $store, bool $webhookMode = false): Nutgram
    {
        $bot = new Nutgram($config->botToken);

        if ($webhookMode) {
            $webhook = new Webhook();
            $bot->setRunningMode($webhook);
        }

        // Global exception handler: log every uncaught exception to Monolog errors channel
        $bot->onException(static function (Nutgram $bot, \Throwable $exception): void {
            $ctx = [
                'update_id' => $bot->update()?->update_id,
                'user_id'   => $bot->userId(),
                'exception' => get_class($exception),
                'file'      => $exception->getFile(),
                'line'      => $exception->getLine(),
            ];
            if (BotLogger::isDev()) {
                $ctx['trace'] = $exception->getTraceAsString();
            }
            BotLogger::errors()->error($exception->getMessage(), $ctx);
        });

        // Global middleware: strict allow-list + per-user single-shop binding + update deduplication + logging
        $bot->middleware(static function (Nutgram $bot, callable $next) use ($store): void {
            $start = microtime(true);
            $update = $bot->update();
            $updateId = $update?->update_id;
            $userId = $bot->userId();
            $logCtx = [
                'update_id' => $updateId,
                'user_id'   => $userId,
                'type'      => $update?->getType()?->value ?? 'unknown',
            ];
            if (BotLogger::isDev()) {
                $text = $bot->message()?->text ?? $bot->callbackQuery()?->data;
                if ($text !== null) {
                    $logCtx['input'] = $text;
                }
            }

            if ($updateId !== null && !$store->markUpdateProcessed((int) $updateId)) {
                BotLogger::requests()->info('telegram_update_duplicate', $logCtx);
                return;
            }

            if ($userId === null) {
                return;
            }

            $shop = $store->resolveShopForUser($userId);
            if ($shop === null) {
                BotLogger::requests()->warning('telegram_update_unauthorized', $logCtx);
                if ($bot->callbackQuery() !== null) {
                    $bot->answerCallbackQuery(text: '⛔️ دسترسی غیرمجاز.', show_alert: true);
                } else {
                    $bot->sendMessage('⛔️ شما مجاز به استفاده از این ربات نیستید.');
                }
                return;
            }

            $logCtx['shop_key'] = $shop['key'];
            $bot->set('shop', $shop);
            $next($bot);

            $logCtx['duration_ms'] = round((microtime(true) - $start) * 1000, 2);
            BotLogger::requests()->info('telegram_update', $logCtx);
        });

        $clientFor = static function (Nutgram $bot): ShopApiClient {
            /** @var array{key: string, name: string, api_base: string, api_token: string} $shop */
            $shop = $bot->get('shop');
            return new ShopApiClient($shop['api_base'], $shop['api_token']);
        };

        $mainMenuKeyboard = static function (): InlineKeyboardMarkup {
            return InlineKeyboardMarkup::make()
                ->addRow(
                    InlineKeyboardButton::make('📦 سفارش‌های پرداخت‌شده', callback_data: 'menu:orders:1')
                )
                ->addRow(
                    InlineKeyboardButton::make('🔍 جستجو و ویرایش موجودی', callback_data: 'menu:stock')
                )
                ->addRow(
                    InlineKeyboardButton::make('🔄 تازه‌سازی', callback_data: 'menu:home'),
                    InlineKeyboardButton::make('❓ راهنما', callback_data: 'menu:help'),
                );
        };

        $backHomeKeyboard = static function (): InlineKeyboardMarkup {
            return InlineKeyboardMarkup::make()->addRow(
                InlineKeyboardButton::make('🏠 منوی اصلی', callback_data: 'menu:home')
            );
        };

        /**
         * Edit the current callback message cleanly, or fall back to sending a new message.
         */
        $render = static function (Nutgram $bot, string $html, ?InlineKeyboardMarkup $keyboard = null, bool $preferEdit = false): void {
            if ($preferEdit && $bot->callbackQuery() !== null && $bot->messageId() !== null) {
                try {
                    $bot->editMessageText(
                        text: $html,
                        parse_mode: ParseMode::HTML,
                        reply_markup: $keyboard,
                    );
                    return;
                } catch (\Throwable) {
                    // Message unchanged or cannot be edited; fall through to sendMessage
                }
            }
            $bot->sendMessage(
                text: $html,
                parse_mode: ParseMode::HTML,
                reply_markup: $keyboard,
            );
        };

        $showOrdersPage = static function (Nutgram $bot, int $page, bool $edit) use ($clientFor, $render, $backHomeKeyboard): void {
            $page = max(1, $page);
            $api = $clientFor($bot);

            try {
                $res = $api->listPaidOrders($page, self::ORDERS_PER_PAGE);
            } catch (ApiException $e) {
                $render($bot, '❌ <b>خطا در دریافت سفارش‌ها</b>' . "\n" . MessageFormatter::e($e->getMessage()), $backHomeKeyboard(), $edit);
                return;
            }

            $orders = $res['data'];
            $total = (int) ($res['total'] ?? count($orders));
            $lastPage = max(1, (int) ($res['last_page'] ?? 1));

            if ($orders === []) {
                $kb = InlineKeyboardMarkup::make()->addRow(
                    InlineKeyboardButton::make('🔄 تلاش مجدد', callback_data: 'menu:orders:1'),
                    InlineKeyboardButton::make('🏠 منوی اصلی', callback_data: 'menu:home'),
                );
                $render($bot, "📭 <b>هیچ سفارش پرداخت‌شده‌ای یافت نشد.</b>", $kb, $edit);
                return;
            }

            $keyboard = InlineKeyboardMarkup::make();
            foreach ($orders as $order) {
                $id     = (int) ($order['id'] ?? 0);
                $num    = (string) ($order['order_number'] ?? "#{$id}");
                $status = MessageFormatter::statusBadge((string) ($order['status'] ?? 'paid'));
                $totalM = MessageFormatter::money($order['total_amount'] ?? 0);
                $keyboard->addRow(
                    InlineKeyboardButton::make("{$status} • {$num} • {$totalM}", callback_data: "order:{$id}:{$page}")
                );
            }

            $navRow = [];
            if ($page > 1) {
                $prev = $page - 1;
                $navRow[] = InlineKeyboardButton::make('➡️ صفحه قبل', callback_data: "menu:orders:{$prev}");
            }
            if ($page < $lastPage) {
                $next = $page + 1;
                $navRow[] = InlineKeyboardButton::make('صفحه بعد ⬅️', callback_data: "menu:orders:{$next}");
            }
            if ($navRow !== []) {
                $keyboard->addRow(...$navRow);
            }

            $keyboard->addRow(
                InlineKeyboardButton::make('🔄 بروزرسانی', callback_data: "menu:orders:{$page}"),
                InlineKeyboardButton::make('🏠 منوی اصلی', callback_data: 'menu:home'),
            );

            $header = implode("\n", [
                '📦 <b>سفارش‌های پرداخت‌شده</b>',
                '━━━━━━━━━━━━━━━━━━',
                "📊 مجموع: <b>{$total}</b> سفارش  |  صفحه <b>{$page}</b> از <b>{$lastPage}</b>",
                '',
                '👇 برای مشاهده جزئیات کامل روی هر سفارش بزنید:',
            ]);

            $render($bot, $header, $keyboard, $edit);
        };

        $showProductSearch = static function (Nutgram $bot, string $query, bool $edit = false) use ($clientFor, $render): void {
            $q = trim($query);
            if ($q === '') {
                $kb = InlineKeyboardMarkup::make()->addRow(
                    InlineKeyboardButton::make('🏠 منوی اصلی', callback_data: 'menu:home')
                );
                $render($bot, MessageFormatter::stockSearchPrompt(), $kb, $edit);
                return;
            }

            $api = $clientFor($bot);
            try {
                $products = $api->searchProducts($q, 10);
            } catch (ApiException $e) {
                $kb = InlineKeyboardMarkup::make()->addRow(
                    InlineKeyboardButton::make('🔍 جستجوی دوباره', callback_data: 'menu:stock'),
                    InlineKeyboardButton::make('🏠 منوی اصلی', callback_data: 'menu:home'),
                );
                $render($bot, '❌ <b>خطا در جستجوی محصول</b>' . "\n" . MessageFormatter::e($e->getMessage()), $kb, $edit);
                return;
            }

            if ($products === []) {
                $kb = InlineKeyboardMarkup::make()->addRow(
                    InlineKeyboardButton::make('🔍 جستجوی دوباره', callback_data: 'menu:stock'),
                    InlineKeyboardButton::make('🏠 منوی اصلی', callback_data: 'menu:home'),
                );
                $render($bot, '🔎 محصولی برای <b>«' . MessageFormatter::e($q) . '»</b> یافت نشد.', $kb, $edit);
                return;
            }

            $keyboard = InlineKeyboardMarkup::make();
            foreach ($products as $product) {
                $pid   = (int) ($product['id'] ?? 0);
                $name  = (string) ($product['name'] ?? "محصول #{$pid}");
                $stock = (int) ($product['stock'] ?? 0);
                $dot   = MessageFormatter::stockDot($stock);
                $keyboard->addRow(
                    InlineKeyboardButton::make("{$dot} {$name}  ({$stock})", callback_data: "prod:{$pid}")
                );
            }
            $keyboard->addRow(
                InlineKeyboardButton::make('🔍 جستجوی جدید', callback_data: 'menu:stock'),
                InlineKeyboardButton::make('🏠 منوی اصلی', callback_data: 'menu:home'),
            );

            $text = implode("\n", [
                '🔎 <b>نتایج جستجو برای «' . MessageFormatter::e($q) . '»</b>',
                '━━━━━━━━━━━━━━━━━━',
                'تعداد نتایج: <b>' . count($products) . '</b>',
                '👇 محصول مورد نظر را انتخاب کنید:',
            ]);

            $render($bot, $text, $keyboard, $edit);
        };

        $createConfirmCard = static function (
            Nutgram $bot,
            int $userId,
            string $shopKey,
            int $variantId,
            string $productName,
            string $variantLabel,
            int $expectedQty,
            int $newQty,
            bool $edit,
        ) use ($store, $config, $render): void {
            $token = $store->createConfirmation(
                shopKey: $shopKey,
                userId: $userId,
                variantId: $variantId,
                productName: $productName,
                variantLabel: $variantLabel,
                expectedQuantity: $expectedQty,
                newQuantity: $newQty,
                ttlSeconds: $config->confirmTtlSeconds,
            );

            $keyboard = InlineKeyboardMarkup::make()
                ->addRow(
                    InlineKeyboardButton::make('✅ تایید و ذخیره', callback_data: "confirm:{$token}"),
                    InlineKeyboardButton::make('❌ انصراف', callback_data: "cancel:{$token}"),
                );

            $render(
                $bot,
                MessageFormatter::stockConfirmCard($productName, $variantLabel, $expectedQty, $newQty),
                $keyboard,
                $edit
            );
        };

        // ── Commands ──────────────────────────────────────────────────────────

        $bot->onCommand('start', static function (Nutgram $bot) use ($store, $mainMenuKeyboard, $render): void {
            $userId = $bot->userId();
            if ($userId !== null) {
                $store->clearSession($userId);
            }
            /** @var array{key: string, name: string} $shop */
            $shop = $bot->get('shop');
            $render($bot, MessageFormatter::welcomeCard($shop['name']), $mainMenuKeyboard(), false);
        });

        $bot->onCommand('help', static function (Nutgram $bot) use ($mainMenuKeyboard, $render): void {
            $render($bot, MessageFormatter::helpCard(), $mainMenuKeyboard(), false);
        });

        $bot->onCommand('cancel', static function (Nutgram $bot) use ($store, $mainMenuKeyboard, $render): void {
            $userId = $bot->userId();
            if ($userId !== null) {
                $store->clearSession($userId);
            }
            $render($bot, '❎ <b>عملیات فعلی لغو شد.</b>', $mainMenuKeyboard(), false);
        });

        $bot->onCommand('orders', static function (Nutgram $bot) use ($store, $showOrdersPage): void {
            $userId = $bot->userId();
            if ($userId !== null) {
                $store->clearSession($userId);
            }
            $showOrdersPage($bot, 1, false);
        });

        $bot->onCommand('stock {query}', static function (Nutgram $bot, string $query) use ($store, $showProductSearch): void {
            $userId = $bot->userId();
            if ($userId !== null) {
                $store->clearSession($userId);
            }
            $showProductSearch($bot, $query, false);
        });

        // ── Menu Navigation Callbacks ─────────────────────────────────────────

        $bot->onCallbackQueryData('menu:home', static function (Nutgram $bot) use ($store, $mainMenuKeyboard, $render): void {
            $bot->answerCallbackQuery();
            $userId = $bot->userId();
            if ($userId !== null) {
                $store->clearSession($userId);
            }
            /** @var array{key: string, name: string} $shop */
            $shop = $bot->get('shop');
            $render($bot, MessageFormatter::welcomeCard($shop['name']), $mainMenuKeyboard(), true);
        });

        $bot->onCallbackQueryData('menu:help', static function (Nutgram $bot) use ($backHomeKeyboard, $render): void {
            $bot->answerCallbackQuery();
            $render($bot, MessageFormatter::helpCard(), $backHomeKeyboard(), true);
        });

        $bot->onCallbackQueryData('menu:orders:{page}', static function (Nutgram $bot, string $page) use ($store, $showOrdersPage): void {
            $bot->answerCallbackQuery();
            $userId = $bot->userId();
            if ($userId !== null) {
                $store->clearSession($userId);
            }
            $showOrdersPage($bot, (int) $page, true);
        });

        $bot->onCallbackQueryData('menu:stock', static function (Nutgram $bot) use ($store, $config, $render): void {
            $bot->answerCallbackQuery();
            $userId = $bot->userId();
            /** @var array{key: string} $shop */
            $shop = $bot->get('shop');
            if ($userId !== null) {
                $store->setSession($userId, $shop['key'], 'awaiting_product_search', [], $config->confirmTtlSeconds);
            }
            $kb = InlineKeyboardMarkup::make()->addRow(
                InlineKeyboardButton::make('🏠 منوی اصلی', callback_data: 'menu:home')
            );
            $render($bot, MessageFormatter::stockSearchPrompt(), $kb, true);
        });

        // ── Order Details Callbacks ───────────────────────────────────────────

        $handleOrderDetails = static function (Nutgram $bot, int $orderId, int $backPage, bool $edit) use ($clientFor, $render): void {
            if ($orderId <= 0) {
                return;
            }
            $api = $clientFor($bot);
            $kb = InlineKeyboardMarkup::make()->addRow(
                InlineKeyboardButton::make('🔙 بازگشت به سفارش‌ها', callback_data: "menu:orders:{$backPage}"),
                InlineKeyboardButton::make('🏠 منوی اصلی', callback_data: 'menu:home'),
            );
            try {
                $order = $api->getOrder($orderId);
            } catch (ApiException $e) {
                $render($bot, '❌ <b>خطا در دریافت جزئیات سفارش</b>' . "\n" . MessageFormatter::e($e->getMessage()), $kb, $edit);
                return;
            }
            $render($bot, MessageFormatter::orderDetails($order), $kb, $edit);
        };

        $bot->onCallbackQueryData('order:{id}:{page}', static function (Nutgram $bot, string $id, string $page) use ($handleOrderDetails): void {
            if (!ctype_digit($id) || !ctype_digit($page)) {
                return;
            }
            $bot->answerCallbackQuery();
            $handleOrderDetails($bot, (int) $id, max(1, (int) $page), true);
        });

        // Kept for paid-order notification alerts (opens as a clean detail card)
        $bot->onCallbackQueryData('order:{id}', static function (Nutgram $bot, string $id) use ($handleOrderDetails): void {
            if (!ctype_digit($id)) {
                return;
            }
            $bot->answerCallbackQuery();
            $handleOrderDetails($bot, (int) $id, 1, false);
        });

        // ── Product & Variant Stock Callbacks ─────────────────────────────────

        $bot->onCallbackQueryData('prod:{id}', static function (Nutgram $bot, string $id) use ($clientFor, $render): void {
            $bot->answerCallbackQuery();
            $productId = (int) $id;
            if ($productId <= 0) {
                return;
            }
            $api = $clientFor($bot);
            $navKb = InlineKeyboardMarkup::make()->addRow(
                InlineKeyboardButton::make('🔍 جستجوی دیگر', callback_data: 'menu:stock'),
                InlineKeyboardButton::make('🏠 منوی اصلی', callback_data: 'menu:home'),
            );

            try {
                $product = $api->getProduct($productId);
            } catch (ApiException $e) {
                $render($bot, '❌ <b>خطا در دریافت محصول</b>' . "\n" . MessageFormatter::e($e->getMessage()), $navKb, true);
                return;
            }

            $variants = is_array($product['variants'] ?? null) ? $product['variants'] : [];
            $activeVariants = array_values(array_filter(
                $variants,
                static fn(array $v): bool => (int) ($v['is_active'] ?? 1) === 1
            ));

            if ($activeVariants === []) {
                $render($bot, '⚠️ هیچ واریانت فعالی برای این محصول یافت نشد.', $navKb, true);
                return;
            }

            $name = (string) ($product['name'] ?? "محصول #{$productId}");
            $keyboard = InlineKeyboardMarkup::make();
            foreach ($activeVariants as $v) {
                $vid   = (int) ($v['id'] ?? 0);
                $label = trim((string) ($v['title'] ?? $v['sku'] ?? "واریانت #{$vid}"));
                $qty   = (int) ($v['inventory']['quantity'] ?? $v['stock'] ?? 0);
                $dot   = MessageFormatter::stockDot($qty);
                $keyboard->addRow(
                    InlineKeyboardButton::make("{$dot} {$label}  •  موجودی: {$qty}", callback_data: "var:{$vid}:{$productId}")
                );
            }
            $keyboard->addRow(
                InlineKeyboardButton::make('🔍 جستجوی دیگر', callback_data: 'menu:stock'),
                InlineKeyboardButton::make('🏠 منوی اصلی', callback_data: 'menu:home'),
            );

            $render($bot, MessageFormatter::productVariantsCard($name, count($activeVariants)), $keyboard, true);
        });

        $bot->onCallbackQueryData('var:{variantId}:{productId}', static function (Nutgram $bot, string $variantId, string $productId) use ($clientFor, $store, $config, $render): void {
            $bot->answerCallbackQuery();
            $vid = (int) $variantId;
            $pid = (int) $productId;
            $userId = $bot->userId();
            if ($userId === null || $vid <= 0 || $pid <= 0) {
                return;
            }

            /** @var array{key: string} $shop */
            $shop = $bot->get('shop');
            $api = $clientFor($bot);

            try {
                $product = $api->getProduct($pid);
            } catch (ApiException $e) {
                $kb = InlineKeyboardMarkup::make()->addRow(
                    InlineKeyboardButton::make('🔙 بازگشت', callback_data: "prod:{$pid}"),
                    InlineKeyboardButton::make('🏠 منوی اصلی', callback_data: 'menu:home'),
                );
                $render($bot, '❌ <b>خطا در دریافت موجودی فعلی</b>' . "\n" . MessageFormatter::e($e->getMessage()), $kb, true);
                return;
            }

            $matched = null;
            foreach (($product['variants'] ?? []) as $v) {
                if ((int) ($v['id'] ?? 0) === $vid) {
                    $matched = $v;
                    break;
                }
            }
            if ($matched === null) {
                $render($bot, '⚠️ واریانت مورد نظر یافت نشد.', null, true);
                return;
            }

            $productName  = (string) ($product['name'] ?? "محصول #{$pid}");
            $variantLabel = trim((string) ($matched['title'] ?? $matched['sku'] ?? "واریانت #{$vid}"));
            $currentQty   = (int) ($matched['inventory']['quantity'] ?? $matched['stock'] ?? 0);

            $store->setSession($userId, $shop['key'], 'awaiting_stock_qty', [
                'variant_id'        => $vid,
                'product_id'        => $pid,
                'product_name'      => $productName,
                'variant_label'     => $variantLabel,
                'expected_quantity' => $currentQty,
            ], $config->confirmTtlSeconds);

            $kb = InlineKeyboardMarkup::make()
                ->addRow(
                    InlineKeyboardButton::make('➕ ۱', callback_data: 'qadj:' . ($currentQty + 1)),
                    InlineKeyboardButton::make('➕ ۵', callback_data: 'qadj:' . ($currentQty + 5)),
                    InlineKeyboardButton::make('➕ ۱۰', callback_data: 'qadj:' . ($currentQty + 10)),
                )
                ->addRow(
                    InlineKeyboardButton::make('➖ ۱', callback_data: 'qadj:' . max(0, $currentQty - 1)),
                    InlineKeyboardButton::make('0️⃣ ناموجود (۰)', callback_data: 'qadj:0'),
                )
                ->addRow(
                    InlineKeyboardButton::make('🔙 بازگشت به واریانت‌ها', callback_data: "prod:{$pid}"),
                    InlineKeyboardButton::make('🏠 منوی اصلی', callback_data: 'menu:home'),
                );

            $render($bot, MessageFormatter::stockEditPrompt($productName, $variantLabel, $currentQty), $kb, true);
        });

        // Quick-adjust stock buttons (still goes through the one-time confirmation card!)
        $bot->onCallbackQueryData('qadj:{newQty}', static function (Nutgram $bot, string $newQty) use ($store, $createConfirmCard): void {
            $userId = $bot->userId();
            if ($userId === null || !ctype_digit($newQty)) {
                $bot->answerCallbackQuery();
                return;
            }
            /** @var array{key: string} $shop */
            $shop = $bot->get('shop');
            $session = $store->getSession($userId, $shop['key']);
            if ($session === null || $session['state'] !== 'awaiting_stock_qty') {
                $bot->answerCallbackQuery(text: '⌛ این صفحه منقضی شده؛ دوباره محصول را انتخاب کنید.', show_alert: true);
                return;
            }

            $bot->answerCallbackQuery();
            $p = $session['payload'];
            $store->clearSession($userId);

            $createConfirmCard(
                $bot,
                $userId,
                $shop['key'],
                (int) $p['variant_id'],
                (string) $p['product_name'],
                (string) $p['variant_label'],
                (int) $p['expected_quantity'],
                (int) $newQty,
                true,
            );
        });

        // ── Free-text handler (product search or custom stock quantity) ───────

        $bot->onText('{text}', static function (Nutgram $bot, string $text) use ($store, $showProductSearch, $createConfirmCard, $render): void {
            if (str_starts_with(trim($text), '/')) {
                return;
            }
            $userId = $bot->userId();
            if ($userId === null) {
                return;
            }
            /** @var array{key: string} $shop */
            $shop = $bot->get('shop');
            $session = $store->getSession($userId, $shop['key']);
            if ($session === null) {
                return;
            }

            if ($session['state'] === 'awaiting_product_search') {
                $store->clearSession($userId);
                $showProductSearch($bot, $text, false);
                return;
            }

            if ($session['state'] !== 'awaiting_stock_qty') {
                return;
            }

            $normalized = strtr(trim($text), [
                '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
                '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
                '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
                '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            ]);

            if (!ctype_digit($normalized)) {
                $render($bot, '⚠️ لطفاً فقط یک <b>عدد صحیح نامنفی</b> ارسال کنید (مثلاً <code>12</code>) یا /cancel بزنید.', null, false);
                return;
            }

            $p = $session['payload'];
            $store->clearSession($userId);

            $createConfirmCard(
                $bot,
                $userId,
                $shop['key'],
                (int) $p['variant_id'],
                (string) $p['product_name'],
                (string) $p['variant_label'],
                (int) $p['expected_quantity'],
                (int) $normalized,
                false,
            );
        });

        // ── One-time Confirmation Callbacks (double-tap safe) ─────────────────

        $bot->onCallbackQueryData('confirm:{token}', static function (Nutgram $bot, string $token) use ($clientFor, $store, $render): void {
            $userId = $bot->userId();
            if ($userId === null) {
                $bot->answerCallbackQuery();
                return;
            }
            /** @var array{key: string} $shop */
            $shop = $bot->get('shop');

            $confirmation = $store->consumeConfirmation($token, $userId, $shop['key']);
            if ($confirmation === null) {
                $bot->answerCallbackQuery(text: '⚠️ این تایید قبلاً استفاده شده یا منقضی شده است.', show_alert: true);
                return;
            }

            $bot->answerCallbackQuery(text: '⏳ در حال ذخیره موجودی...');
            $api = $clientFor($bot);

            $doneKb = InlineKeyboardMarkup::make()->addRow(
                InlineKeyboardButton::make('🔍 جستجوی محصول دیگر', callback_data: 'menu:stock'),
                InlineKeyboardButton::make('🏠 منوی اصلی', callback_data: 'menu:home'),
            );

            try {
                $updated = $api->updateVariantStock(
                    (int) $confirmation['variant_id'],
                    (int) $confirmation['new_quantity'],
                    (int) $confirmation['expected_quantity'],
                );
                $finalQty = (int) ($updated['inventory']['quantity'] ?? $confirmation['new_quantity']);
                $render(
                    $bot,
                    MessageFormatter::stockUpdatedCard(
                        (string) $confirmation['product_name'],
                        (string) $confirmation['variant_label'],
                        $finalQty,
                    ),
                    $doneKb,
                    true,
                );
            } catch (ApiException $e) {
                if ($e->httpStatus === 409) {
                    $render($bot, MessageFormatter::stockConflictCard(), $doneKb, true);
                    return;
                }
                $render($bot, '❌ <b>خطا در تغییر موجودی</b>' . "\n" . MessageFormatter::e($e->getMessage()), $doneKb, true);
            }
        });

        $bot->onCallbackQueryData('cancel:{token}', static function (Nutgram $bot, string $token) use ($store, $render): void {
            $userId = $bot->userId();
            if ($userId === null) {
                $bot->answerCallbackQuery();
                return;
            }
            /** @var array{key: string} $shop */
            $shop = $bot->get('shop');

            $consumed = $store->consumeConfirmation($token, $userId, $shop['key']);
            if ($consumed === null) {
                $bot->answerCallbackQuery(text: '⚠️ این درخواست قبلاً پردازش یا منقضی شده است.', show_alert: true);
                return;
            }

            $bot->answerCallbackQuery(text: 'لغو شد.');
            $kb = InlineKeyboardMarkup::make()->addRow(
                InlineKeyboardButton::make('🔍 جستجوی محصول دیگر', callback_data: 'menu:stock'),
                InlineKeyboardButton::make('🏠 منوی اصلی', callback_data: 'menu:home'),
            );
            $render($bot, '❌ <b>تغییر موجودی لغو شد.</b>', $kb, true);
        });

        return $bot;
    }
}
