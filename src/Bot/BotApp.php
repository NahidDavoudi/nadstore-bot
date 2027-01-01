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
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

final class BotApp
{
    public static function create(BotConfig $config, StateStore $store, bool $webhookMode = false): Nutgram
    {
        $bot = new Nutgram($config->botToken);

        if ($webhookMode) {
            $webhook = new Webhook();
            if ($config->webhookSecret !== '') {
                $webhook->setSecretToken($config->webhookSecret);
            }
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
        $bot->middleware(static function (Nutgram $bot, callable $next) use ($config, $store): void {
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
                return; // Duplicate Telegram update retry — ignore safely
            }

            if ($userId === null) {
                return;
            }

            $shop = $config->resolveShopForUser($userId);
            if ($shop === null) {
                BotLogger::requests()->warning('telegram_update_unauthorized', $logCtx);
                if ($bot->callbackQuery() !== null) {
                    $bot->answerCallbackQuery(text: 'دسترسی غیرمجاز.', show_alert: true);
                } else {
                    $bot->sendMessage('شما مجاز به استفاده از این ربات نیستید.');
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

        $bot->onCommand('start', static function (Nutgram $bot): void {
            /** @var array{key: string, name: string} $shop */
            $shop = $bot->get('shop');
            $bot->sendMessage(
                "خوش آمدید! فروشگاه متصل: {$shop['name']}\n\n"
                . "دستورات:\n"
                . "• /orders — لیست آخرین سفارش‌های پرداخت‌شده\n"
                . "• /stock <نام محصول> — جستجو و ویرایش موجودی\n"
                . "• /cancel — لغو عملیات فعلی"
            );
        });

        $bot->onCommand('help', static function (Nutgram $bot): void {
            $bot->sendMessage(
                "دستورات:\n"
                . "• /orders — لیست آخرین سفارش‌های پرداخت‌شده\n"
                . "• /stock <نام محصول> — جستجو و ویرایش موجودی\n"
                . "• /cancel — لغو عملیات فعلی"
            );
        });

        $bot->onCommand('cancel', static function (Nutgram $bot) use ($store): void {
            $userId = $bot->userId();
            if ($userId !== null) {
                $store->clearSession($userId);
            }
            $bot->sendMessage('عملیات فعلی لغو شد.');
        });

        $bot->onCommand('orders', static function (Nutgram $bot) use ($clientFor): void {
            $api = $clientFor($bot);
            try {
                $res = $api->listPaidOrders(1, 10);
            } catch (ApiException $e) {
                $bot->sendMessage('خطا در دریافت سفارش‌ها: ' . $e->getMessage());
                return;
            }

            $orders = $res['data'];
            if ($orders === []) {
                $bot->sendMessage('هیچ سفارش پرداخت‌شده‌ای یافت نشد.');
                return;
            }

            $keyboard = InlineKeyboardMarkup::make();
            foreach ($orders as $order) {
                $id = (int) ($order['id'] ?? 0);
                $num = (string) ($order['order_number'] ?? "#{$id}");
                $total = MessageFormatter::money($order['total_amount'] ?? 0);
                $status = MessageFormatter::statusLabel((string) ($order['status'] ?? 'paid'));
                $keyboard->addRow(
                    InlineKeyboardButton::make("{$num} | {$status} | {$total}", callback_data: "order:{$id}")
                );
            }

            $bot->sendMessage('آخرین سفارش‌های پرداخت‌شده (برای جزئیات روی سفارش بزنید):', reply_markup: $keyboard);
        });

        $bot->onCommand('stock {query}', static function (Nutgram $bot, string $query) use ($clientFor): void {
            $q = trim($query);
            if ($q === '') {
                $bot->sendMessage('مثال: /stock کیف');
                return;
            }

            $api = $clientFor($bot);
            try {
                $products = $api->searchProducts($q, 10);
            } catch (ApiException $e) {
                $bot->sendMessage('خطا در جستجوی محصول: ' . $e->getMessage());
                return;
            }

            if ($products === []) {
                $bot->sendMessage("محصولی برای «{$q}» یافت نشد.");
                return;
            }

            $keyboard = InlineKeyboardMarkup::make();
            foreach ($products as $product) {
                $pid = (int) ($product['id'] ?? 0);
                $name = (string) ($product['name'] ?? "محصول #{$pid}");
                $stock = (int) ($product['stock'] ?? 0);
                $keyboard->addRow(
                    InlineKeyboardButton::make("{$name} (موجودی: {$stock})", callback_data: "prod:{$pid}")
                );
            }

            $bot->sendMessage("نتایج جستجو برای «{$q}»:", reply_markup: $keyboard);
        });

        $bot->onCallbackQueryData('order:{id}', static function (Nutgram $bot, string $id) use ($clientFor): void {
            $bot->answerCallbackQuery();
            $orderId = (int) $id;
            if ($orderId <= 0) {
                return;
            }
            $api = $clientFor($bot);
            try {
                $order = $api->getOrder($orderId);
            } catch (ApiException $e) {
                $bot->sendMessage('خطا در دریافت جزئیات سفارش: ' . $e->getMessage());
                return;
            }
            $bot->sendMessage(MessageFormatter::orderDetails($order));
        });

        $bot->onCallbackQueryData('prod:{id}', static function (Nutgram $bot, string $id) use ($clientFor): void {
            $bot->answerCallbackQuery();
            $productId = (int) $id;
            if ($productId <= 0) {
                return;
            }
            $api = $clientFor($bot);
            try {
                $product = $api->getProduct($productId);
            } catch (ApiException $e) {
                $bot->sendMessage('خطا در دریافت محصول: ' . $e->getMessage());
                return;
            }

            $variants = is_array($product['variants'] ?? null) ? $product['variants'] : [];
            $activeVariants = array_values(array_filter(
                $variants,
                static fn(array $v): bool => (int) ($v['is_active'] ?? 1) === 1
            ));

            if ($activeVariants === []) {
                $bot->sendMessage('هیچ واریانت فعالی برای این محصول یافت نشد.');
                return;
            }

            $name = (string) ($product['name'] ?? "محصول #{$productId}");
            $keyboard = InlineKeyboardMarkup::make();
            foreach ($activeVariants as $v) {
                $vid = (int) ($v['id'] ?? 0);
                $label = trim((string) ($v['title'] ?? $v['sku'] ?? "واریانت #{$vid}"));
                $qty = (int) ($v['inventory']['quantity'] ?? $v['stock'] ?? 0);
                $keyboard->addRow(
                    InlineKeyboardButton::make("{$label} — موجودی فعلی: {$qty}", callback_data: "var:{$vid}:{$productId}")
                );
            }

            $bot->sendMessage("محصول: {$name}\nواریانت مورد نظر را انتخاب کنید:", reply_markup: $keyboard);
        });

        $bot->onCallbackQueryData('var:{variantId}:{productId}', static function (Nutgram $bot, string $variantId, string $productId) use ($clientFor, $store, $config): void {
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
                $bot->sendMessage('خطا در دریافت موجودی فعلی: ' . $e->getMessage());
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
                $bot->sendMessage('واریانت یافت نشد.');
                return;
            }

            $productName = (string) ($product['name'] ?? "محصول #{$pid}");
            $variantLabel = trim((string) ($matched['title'] ?? $matched['sku'] ?? "واریانت #{$vid}"));
            $currentQty = (int) ($matched['inventory']['quantity'] ?? $matched['stock'] ?? 0);

            $store->setSession($userId, $shop['key'], 'awaiting_stock_qty', [
                'variant_id' => $vid,
                'product_id' => $pid,
                'product_name' => $productName,
                'variant_label' => $variantLabel,
                'expected_quantity' => $currentQty,
            ], $config->confirmTtlSeconds);

            $bot->sendMessage(
                "محصول: {$productName}\n"
                . "واریانت: {$variantLabel}\n"
                . "موجودی فعلی: {$currentQty}\n\n"
                . "مقدار جدید موجودی را به‌صورت عدد صحیح نامنفی ارسال کنید (یا /cancel برای انصراف):"
            );
        });

        $bot->onText('^(?!\/)(.+)$', static function (Nutgram $bot, string $text) use ($store, $config): void {
            $userId = $bot->userId();
            if ($userId === null) {
                return;
            }
            /** @var array{key: string} $shop */
            $shop = $bot->get('shop');
            $session = $store->getSession($userId, $shop['key']);
            if ($session === null || $session['state'] !== 'awaiting_stock_qty') {
                return;
            }

            $normalized = strtr(trim($text), [
                '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
                '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
                '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
                '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            ]);

            if (!ctype_digit($normalized)) {
                $bot->sendMessage('لطفاً فقط یک عدد صحیح نامنفی ارسال کنید (مثلاً 12) یا /cancel بزنید.');
                return;
            }

            $newQty = (int) $normalized;
            $p = $session['payload'];
            $store->clearSession($userId);

            $token = $store->createConfirmation(
                shopKey: $shop['key'],
                userId: $userId,
                variantId: (int) $p['variant_id'],
                productName: (string) $p['product_name'],
                variantLabel: (string) $p['variant_label'],
                expectedQuantity: (int) $p['expected_quantity'],
                newQuantity: $newQty,
                ttlSeconds: $config->confirmTtlSeconds,
            );

            $keyboard = InlineKeyboardMarkup::make()->addRow(
                InlineKeyboardButton::make('✅ تایید تغییر موجودی', callback_data: "confirm:{$token}"),
                InlineKeyboardButton::make('❌ انصراف', callback_data: "cancel:{$token}"),
            );

            $bot->sendMessage(
                "آیا تغییر موجودی زیر را تایید می‌کنید؟\n\n"
                . "محصول: {$p['product_name']}\n"
                . "واریانت: {$p['variant_label']}\n"
                . "موجودی فعلی: {$p['expected_quantity']}\n"
                . "موجودی جدید: {$newQty}",
                reply_markup: $keyboard
            );
        });

        $bot->onCallbackQueryData('confirm:{token}', static function (Nutgram $bot, string $token) use ($clientFor, $store): void {
            $userId = $bot->userId();
            if ($userId === null) {
                $bot->answerCallbackQuery();
                return;
            }
            /** @var array{key: string} $shop */
            $shop = $bot->get('shop');

            $confirmation = $store->consumeConfirmation($token, $userId, $shop['key']);
            if ($confirmation === null) {
                $bot->answerCallbackQuery(text: 'این تایید قبلاً استفاده شده یا منقضی شده است.', show_alert: true);
                return;
            }

            $bot->answerCallbackQuery(text: 'در حال اعمال تغییر...');
            $api = $clientFor($bot);

            try {
                $updated = $api->updateVariantStock(
                    (int) $confirmation['variant_id'],
                    (int) $confirmation['new_quantity'],
                    (int) $confirmation['expected_quantity'],
                );
                $finalQty = (int) ($updated['inventory']['quantity'] ?? $confirmation['new_quantity']);
                $bot->sendMessage(
                    "✅ موجودی با موفقیت به‌روزرسانی شد.\n"
                    . "محصول: {$confirmation['product_name']}\n"
                    . "واریانت: {$confirmation['variant_label']}\n"
                    . "موجودی جدید: {$finalQty}"
                );
            } catch (ApiException $e) {
                if ($e->httpStatus === 409) {
                    $bot->sendMessage(
                        "⚠️ موجودی این محصول قبل از تایید شما تغییر کرده بود و بازنویسی نشد.\n"
                        . "لطفاً دوباره /stock بزنید و مقدار فعلی را بررسی کنید."
                    );
                    return;
                }
                $bot->sendMessage('خطا در تغییر موجودی: ' . $e->getMessage());
            }
        });

        $bot->onCallbackQueryData('cancel:{token}', static function (Nutgram $bot, string $token) use ($store): void {
            $userId = $bot->userId();
            if ($userId === null) {
                $bot->answerCallbackQuery();
                return;
            }
            /** @var array{key: string} $shop */
            $shop = $bot->get('shop');

            $consumed = $store->consumeConfirmation($token, $userId, $shop['key']);
            if ($consumed === null) {
                $bot->answerCallbackQuery(text: 'این درخواست قبلاً پردازش یا منقضی شده است.', show_alert: true);
                return;
            }
            $bot->answerCallbackQuery(text: 'لغو شد.');
            $bot->sendMessage('تغییر موجودی لغو شد.');
        });

        return $bot;
    }
}
