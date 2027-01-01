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
    private const ORDERS_PER_PAGE = 6;
    private const PRODUCTS_PER_PAGE = 8;
    private const ALLOWED_ORDER_FILTERS = ['paid_group', 'paid', 'processing', 'shipped', 'delivered', 'pending_payment', 'cancelled'];
    private const ALLOWED_NEXT_ORDER_STATUSES = ['processing', 'shipped', 'delivered'];

    public static function create(BotConfig $config, StateStore $store, bool $webhookMode = false): Nutgram
    {
        $bot = new Nutgram($config->botToken);

        if ($webhookMode) {
            $webhook = new Webhook();
            $bot->setRunningMode($webhook);
        }

        // Global exception handler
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

        // Global middleware: dedup + allow-list + single-shop binding + logging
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
                    InlineKeyboardButton::make('📊 آمار و داشبورد', callback_data: 'menu:stats'),
                    InlineKeyboardButton::make('📈 گزارش فروش', callback_data: 'menu:rev:7'),
                )
                ->addRow(
                    InlineKeyboardButton::make('📦 سفارش‌ها', callback_data: 'menu:orders:paid_group:1'),
                    InlineKeyboardButton::make('⚠️ کم‌موجودی‌ها', callback_data: 'menu:lowstock'),
                )
                ->addRow(
                    InlineKeyboardButton::make('🛍 محصولات', callback_data: 'menu:products:1'),
                    InlineKeyboardButton::make('🔍 جستجوی موجودی', callback_data: 'menu:stock'),
                )
                ->addRow(
                    InlineKeyboardButton::make('🏆 پرفروش‌ترین‌ها', callback_data: 'menu:top'),
                    InlineKeyboardButton::make('🏷 تخفیف‌های فعال', callback_data: 'menu:discounts'),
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
                    // Unchanged text or uneditable message; fall through to sendMessage
                }
            }
            $bot->sendMessage(
                text: $html,
                parse_mode: ParseMode::HTML,
                reply_markup: $keyboard,
            );
        };

        $orderFilterLabel = static function (string $status): string {
            return match ($status) {
                'paid_group'      => 'همه پرداخت‌شده‌ها',
                'paid'            => '✅ پرداخت‌شده',
                'processing'      => '⚙️ در حال پردازش',
                'shipped'         => '🚚 ارسال‌شده',
                'delivered'       => '📦 تحویل‌شده',
                'pending_payment' => '🟡 در انتظار پرداخت',
                'cancelled'       => '🚫 لغو‌شده',
                default           => $status,
            };
        };

        // ── Shared screen renderers ───────────────────────────────────────────

        $showStats = static function (Nutgram $bot, bool $edit) use ($clientFor, $render): void {
            /** @var array{key: string, name: string} $shop */
            $shop = $bot->get('shop');
            $kb = InlineKeyboardMarkup::make()
                ->addRow(
                    InlineKeyboardButton::make('📈 گزارش ۷ روزه', callback_data: 'menu:rev:7'),
                    InlineKeyboardButton::make('⚠️ کم‌موجودی‌ها', callback_data: 'menu:lowstock'),
                )
                ->addRow(
                    InlineKeyboardButton::make('🔄 بروزرسانی', callback_data: 'menu:stats'),
                    InlineKeyboardButton::make('🏠 منوی اصلی', callback_data: 'menu:home'),
                );
            try {
                $stats = $clientFor($bot)->getDashboardStats();
                $render($bot, MessageFormatter::dashboardStatsCard($shop['name'], $stats), $kb, $edit);
            } catch (ApiException $e) {
                $render($bot, '❌ <b>خطا در دریافت آمار</b>' . "\n" . MessageFormatter::e($e->getMessage()), $kb, $edit);
            }
        };

        $showRevenue = static function (Nutgram $bot, int $days, bool $edit) use ($clientFor, $render): void {
            $days = in_array($days, [7, 30], true) ? $days : 7;
            $kb = InlineKeyboardMarkup::make()
                ->addRow(
                    InlineKeyboardButton::make(($days === 7 ? '• ' : '') . '۷ روز اخیر', callback_data: 'menu:rev:7'),
                    InlineKeyboardButton::make(($days === 30 ? '• ' : '') . '۳۰ روز اخیر', callback_data: 'menu:rev:30'),
                )
                ->addRow(
                    InlineKeyboardButton::make('🔄 بروزرسانی', callback_data: "menu:rev:{$days}"),
                    InlineKeyboardButton::make('🏠 منوی اصلی', callback_data: 'menu:home'),
                );
            try {
                $rows = $clientFor($bot)->getRevenue($days);
                $render($bot, MessageFormatter::revenueChartCard($days, $rows), $kb, $edit);
            } catch (ApiException $e) {
                $render($bot, '❌ <b>خطا در دریافت گزارش فروش</b>' . "\n" . MessageFormatter::e($e->getMessage()), $kb, $edit);
            }
        };

        $showTopProducts = static function (Nutgram $bot, bool $edit) use ($clientFor, $render): void {
            $kb = InlineKeyboardMarkup::make()->addRow(
                InlineKeyboardButton::make('🔄 بروزرسانی', callback_data: 'menu:top'),
                InlineKeyboardButton::make('🏠 منوی اصلی', callback_data: 'menu:home'),
            );
            try {
                $products = $clientFor($bot)->getTopProducts(5);
                $render($bot, MessageFormatter::topProductsCard($products), $kb, $edit);
            } catch (ApiException $e) {
                $render($bot, '❌ <b>خطا در دریافت پرفروش‌ترین‌ها</b>' . "\n" . MessageFormatter::e($e->getMessage()), $kb, $edit);
            }
        };

        $showLowStock = static function (Nutgram $bot, bool $edit) use ($clientFor, $render): void {
            $threshold = 5;
            try {
                $items = $clientFor($bot)->getLowStockProducts($threshold);
            } catch (ApiException $e) {
                $kb = InlineKeyboardMarkup::make()->addRow(
                    InlineKeyboardButton::make('🔄 تلاش مجدد', callback_data: 'menu:lowstock'),
                    InlineKeyboardButton::make('🏠 منوی اصلی', callback_data: 'menu:home'),
                );
                $render($bot, '❌ <b>خطا در دریافت کم‌موجودی‌ها</b>' . "\n" . MessageFormatter::e($e->getMessage()), $kb, $edit);
                return;
            }

            $kb = InlineKeyboardMarkup::make();
            foreach ($items as $item) {
                $pid   = (int) ($item['id'] ?? 0);
                $vid   = (int) ($item['variant_id'] ?? 0);
                $name  = (string) ($item['name'] ?? 'محصول');
                $varT  = trim((string) ($item['variant_title'] ?? ''));
                $qty   = (int) ($item['stock'] ?? 0);
                $dot   = MessageFormatter::stockDot($qty);
                $label = $varT !== '' ? "{$name} ({$varT})" : $name;
                $cb    = $vid > 0 ? "var:{$vid}:{$pid}" : "prod:{$pid}";
                $kb->addRow(
                    InlineKeyboardButton::make("{$dot} {$label}  •  موجودی: {$qty}", callback_data: $cb)
                );
            }
            $kb->addRow(
                InlineKeyboardButton::make('🔄 بروزرسانی', callback_data: 'menu:lowstock'),
                InlineKeyboardButton::make('🏠 منوی اصلی', callback_data: 'menu:home'),
            );

            $render($bot, MessageFormatter::lowStockCard($items, $threshold), $kb, $edit);
        };

        $showDiscounts = static function (Nutgram $bot, bool $edit) use ($clientFor, $render): void {
            $kb = InlineKeyboardMarkup::make()->addRow(
                InlineKeyboardButton::make('🔄 بروزرسانی', callback_data: 'menu:discounts'),
                InlineKeyboardButton::make('🏠 منوی اصلی', callback_data: 'menu:home'),
            );
            try {
                $discounts = $clientFor($bot)->getActiveDiscounts();
                $render($bot, MessageFormatter::activeDiscountsCard($discounts), $kb, $edit);
            } catch (ApiException $e) {
                $render($bot, '❌ <b>خطا در دریافت تخفیف‌ها</b>' . "\n" . MessageFormatter::e($e->getMessage()), $kb, $edit);
            }
        };

        $showOrdersPage = static function (Nutgram $bot, string $status, int $page, bool $edit) use ($clientFor, $render, $orderFilterLabel): void {
            $status = in_array($status, self::ALLOWED_ORDER_FILTERS, true) ? $status : 'paid_group';
            $page = max(1, $page);

            try {
                $res = $clientFor($bot)->listOrders($page, self::ORDERS_PER_PAGE, $status);
            } catch (ApiException $e) {
                $kb = InlineKeyboardMarkup::make()->addRow(
                    InlineKeyboardButton::make('🔄 تلاش مجدد', callback_data: "menu:orders:{$status}:1"),
                    InlineKeyboardButton::make('🏠 منوی اصلی', callback_data: 'menu:home'),
                );
                $render($bot, '❌ <b>خطا در دریافت سفارش‌ها</b>' . "\n" . MessageFormatter::e($e->getMessage()), $kb, $edit);
                return;
            }

            $orders = $res['data'];
            $total = (int) ($res['total'] ?? count($orders));
            $lastPage = max(1, (int) ($res['last_page'] ?? 1));

            $keyboard = InlineKeyboardMarkup::make()
                ->addRow(
                    InlineKeyboardButton::make(($status === 'paid_group' ? '• ' : '') . 'همه پرداخت‌شده', callback_data: 'menu:orders:paid_group:1'),
                    InlineKeyboardButton::make(($status === 'paid' ? '• ' : '') . '✅ جدید', callback_data: 'menu:orders:paid:1'),
                    InlineKeyboardButton::make(($status === 'processing' ? '• ' : '') . '⚙️ پردازش', callback_data: 'menu:orders:processing:1'),
                )
                ->addRow(
                    InlineKeyboardButton::make(($status === 'shipped' ? '• ' : '') . '🚚 ارسال‌شده', callback_data: 'menu:orders:shipped:1'),
                    InlineKeyboardButton::make(($status === 'pending_payment' ? '• ' : '') . '🟡 در انتظار', callback_data: 'menu:orders:pending_payment:1'),
                    InlineKeyboardButton::make(($status === 'cancelled' ? '• ' : '') . '🚫 لغو‌شده', callback_data: 'menu:orders:cancelled:1'),
                );

            foreach ($orders as $order) {
                $id     = (int) ($order['id'] ?? 0);
                $num    = (string) ($order['order_number'] ?? "#{$id}");
                $badge  = MessageFormatter::statusBadge((string) ($order['status'] ?? 'paid'));
                $totalM = MessageFormatter::money($order['total_amount'] ?? 0);
                $keyboard->addRow(
                    InlineKeyboardButton::make("{$badge} • {$num} • {$totalM}", callback_data: "ordview:{$id}:{$status}:{$page}")
                );
            }

            $navRow = [];
            if ($page > 1) {
                $prev = $page - 1;
                $navRow[] = InlineKeyboardButton::make('➡️ صفحه قبل', callback_data: "menu:orders:{$status}:{$prev}");
            }
            if ($page < $lastPage) {
                $next = $page + 1;
                $navRow[] = InlineKeyboardButton::make('صفحه بعد ⬅️', callback_data: "menu:orders:{$status}:{$next}");
            }
            if ($navRow !== []) {
                $keyboard->addRow(...$navRow);
            }

            $keyboard->addRow(
                InlineKeyboardButton::make('🔄 بروزرسانی', callback_data: "menu:orders:{$status}:{$page}"),
                InlineKeyboardButton::make('🏠 منوی اصلی', callback_data: 'menu:home'),
            );

            $filterTitle = $orderFilterLabel($status);
            $header = $orders === []
                ? "📭 <b>سفارش‌ها — {$filterTitle}</b>\n━━━━━━━━━━━━━━━━━━\nموردی در این فیلتر یافت نشد."
                : implode("\n", [
                    "📦 <b>سفارش‌ها — {$filterTitle}</b>",
                    '━━━━━━━━━━━━━━━━━━',
                    "📊 مجموع: <b>{$total}</b> سفارش  |  صفحه <b>{$page}</b> از <b>{$lastPage}</b>",
                    '👇 برای جزئیات و تغییر وضعیت روی سفارش بزنید:',
                ]);

            $render($bot, $header, $keyboard, $edit);
        };

        $showProductsPage = static function (Nutgram $bot, int $page, string $query, bool $edit) use ($clientFor, $render): void {
            $page = max(1, $page);
            $q = trim($query);

            try {
                $res = $clientFor($bot)->listProducts($page, self::PRODUCTS_PER_PAGE, $q);
            } catch (ApiException $e) {
                $kb = InlineKeyboardMarkup::make()->addRow(
                    InlineKeyboardButton::make('🔄 تلاش مجدد', callback_data: 'menu:products:1'),
                    InlineKeyboardButton::make('🏠 منوی اصلی', callback_data: 'menu:home'),
                );
                $render($bot, '❌ <b>خطا در دریافت محصولات</b>' . "\n" . MessageFormatter::e($e->getMessage()), $kb, $edit);
                return;
            }

            $products = $res['data'];
            $total = (int) ($res['total'] ?? count($products));
            $lastPage = max(1, (int) ($res['last_page'] ?? 1));

            $keyboard = InlineKeyboardMarkup::make();
            foreach ($products as $product) {
                $pid    = (int) ($product['id'] ?? 0);
                $name   = (string) ($product['name'] ?? "محصول #{$pid}");
                $stock  = (int) ($product['stock'] ?? 0);
                $active = (int) ($product['is_active'] ?? 1) === 1;
                $dot    = $active ? MessageFormatter::stockDot($stock) : '⛔️';
                $suffix = $active ? "({$stock})" : '(غیرفعال)';
                $keyboard->addRow(
                    InlineKeyboardButton::make("{$dot} {$name}  {$suffix}", callback_data: "prod:{$pid}")
                );
            }

            if ($q === '') {
                $navRow = [];
                if ($page > 1) {
                    $prev = $page - 1;
                    $navRow[] = InlineKeyboardButton::make('➡️ قبلی', callback_data: "menu:products:{$prev}");
                }
                if ($page < $lastPage) {
                    $next = $page + 1;
                    $navRow[] = InlineKeyboardButton::make('بعدی ⬅️', callback_data: "menu:products:{$next}");
                }
                if ($navRow !== []) {
                    $keyboard->addRow(...$navRow);
                }
            }

            $keyboard->addRow(
                InlineKeyboardButton::make('🔍 جستجوی محصول', callback_data: 'menu:stock'),
                InlineKeyboardButton::make('🏠 منوی اصلی', callback_data: 'menu:home'),
            );

            $title = $q !== ''
                ? '🔎 <b>نتایج جستجو برای «' . MessageFormatter::e($q) . '»</b>'
                : '🛍 <b>لیست محصولات فروشگاه</b>';

            $header = $products === []
                ? "{$title}\n━━━━━━━━━━━━━━━━━━\nمحصولی یافت نشد."
                : implode("\n", [
                    $title,
                    '━━━━━━━━━━━━━━━━━━',
                    "📊 مجموع: <b>{$total}</b> محصول  |  صفحه <b>{$page}</b> از <b>{$lastPage}</b>",
                    '👇 برای مدیریت موجودی یا فعال/غیرفعال کردن بزنید:',
                ]);

            $render($bot, $header, $keyboard, $edit);
        };

        $handleOrderDetails = static function (Nutgram $bot, int $orderId, string $backStatus, int $backPage, bool $edit) use ($clientFor, $render): void {
            if ($orderId <= 0) {
                return;
            }
            $backStatus = in_array($backStatus, self::ALLOWED_ORDER_FILTERS, true) ? $backStatus : 'paid_group';
            $backKb = InlineKeyboardMarkup::make()->addRow(
                InlineKeyboardButton::make('🔙 بازگشت به سفارش‌ها', callback_data: "menu:orders:{$backStatus}:{$backPage}"),
                InlineKeyboardButton::make('🏠 منوی اصلی', callback_data: 'menu:home'),
            );

            try {
                $order = $clientFor($bot)->getOrder($orderId);
            } catch (ApiException $e) {
                $render($bot, '❌ <b>خطا در دریافت جزئیات سفارش</b>' . "\n" . MessageFormatter::e($e->getMessage()), $backKb, $edit);
                return;
            }

            $status = (string) ($order['status'] ?? '');
            $kb = InlineKeyboardMarkup::make();

            if ($status === 'paid') {
                $kb->addRow(
                    InlineKeyboardButton::make('⚙️ شروع پردازش', callback_data: "ordact:{$orderId}:processing"),
                );
            } elseif ($status === 'processing') {
                $kb->addRow(
                    InlineKeyboardButton::make('🚚 ثبت ارسال + کد رهگیری', callback_data: "ordtrk:{$orderId}:shipped"),
                    InlineKeyboardButton::make('🚚 ارسال بدون کد', callback_data: "ordact:{$orderId}:shipped"),
                );
            } elseif ($status === 'shipped') {
                $kb->addRow(
                    InlineKeyboardButton::make('📦 ثبت تحویل به مشتری', callback_data: "ordact:{$orderId}:delivered"),
                );
            }

            if (in_array($status, ['paid', 'processing', 'shipped'], true)) {
                $kb->addRow(
                    InlineKeyboardButton::make('📮 ثبت / ویرایش کد رهگیری', callback_data: "ordtrk:{$orderId}:{$status}"),
                );
            }

            $kb->addRow(
                InlineKeyboardButton::make('🔙 بازگشت به سفارش‌ها', callback_data: "menu:orders:{$backStatus}:{$backPage}"),
                InlineKeyboardButton::make('🏠 منوی اصلی', callback_data: 'menu:home'),
            );

            $render($bot, MessageFormatter::orderDetails($order), $kb, $edit);
        };

        $createStockConfirmCard = static function (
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

            $keyboard = InlineKeyboardMarkup::make()->addRow(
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

        $createActionConfirmCard = static function (
            Nutgram $bot,
            int $userId,
            string $shopKey,
            string $actionType,
            array $payload,
            string $html,
            bool $edit,
        ) use ($store, $config, $render): void {
            $token = $store->createActionConfirmation($shopKey, $userId, $actionType, $payload, $config->confirmTtlSeconds);
            $kb = InlineKeyboardMarkup::make()->addRow(
                InlineKeyboardButton::make('✅ تایید و اعمال', callback_data: "actok:{$token}"),
                InlineKeyboardButton::make('❌ انصراف', callback_data: "actno:{$token}"),
            );
            $render($bot, $html, $kb, $edit);
        };

        // ── Commands ──────────────────────────────────────────────────────────

        $bot->onCommand('start', static function (Nutgram $bot) use ($store, $mainMenuKeyboard, $render): void {
            if (($uid = $bot->userId()) !== null) {
                $store->clearSession($uid);
            }
            /** @var array{key: string, name: string} $shop */
            $shop = $bot->get('shop');
            $render($bot, MessageFormatter::welcomeCard($shop['name']), $mainMenuKeyboard(), false);
        });

        $bot->onCommand('help', static function (Nutgram $bot) use ($mainMenuKeyboard, $render): void {
            $render($bot, MessageFormatter::helpCard(), $mainMenuKeyboard(), false);
        });

        $bot->onCommand('cancel', static function (Nutgram $bot) use ($store, $mainMenuKeyboard, $render): void {
            if (($uid = $bot->userId()) !== null) {
                $store->clearSession($uid);
            }
            $render($bot, '❎ <b>عملیات فعلی لغو شد.</b>', $mainMenuKeyboard(), false);
        });

        $bot->onCommand('stats', static function (Nutgram $bot) use ($store, $showStats): void {
            if (($uid = $bot->userId()) !== null) {
                $store->clearSession($uid);
            }
            $showStats($bot, false);
        });

        $bot->onCommand('revenue', static function (Nutgram $bot) use ($store, $showRevenue): void {
            if (($uid = $bot->userId()) !== null) {
                $store->clearSession($uid);
            }
            $showRevenue($bot, 7, false);
        });

        $bot->onCommand('top', static function (Nutgram $bot) use ($store, $showTopProducts): void {
            if (($uid = $bot->userId()) !== null) {
                $store->clearSession($uid);
            }
            $showTopProducts($bot, false);
        });

        $bot->onCommand('lowstock', static function (Nutgram $bot) use ($store, $showLowStock): void {
            if (($uid = $bot->userId()) !== null) {
                $store->clearSession($uid);
            }
            $showLowStock($bot, false);
        });

        $bot->onCommand('discounts', static function (Nutgram $bot) use ($store, $showDiscounts): void {
            if (($uid = $bot->userId()) !== null) {
                $store->clearSession($uid);
            }
            $showDiscounts($bot, false);
        });

        $bot->onCommand('orders', static function (Nutgram $bot) use ($store, $showOrdersPage): void {
            if (($uid = $bot->userId()) !== null) {
                $store->clearSession($uid);
            }
            $showOrdersPage($bot, 'paid_group', 1, false);
        });

        $bot->onCommand('products', static function (Nutgram $bot) use ($store, $showProductsPage): void {
            if (($uid = $bot->userId()) !== null) {
                $store->clearSession($uid);
            }
            $showProductsPage($bot, 1, '', false);
        });

        $bot->onCommand('stock {query}', static function (Nutgram $bot, string $query) use ($store, $showProductsPage): void {
            if (($uid = $bot->userId()) !== null) {
                $store->clearSession($uid);
            }
            $showProductsPage($bot, 1, $query, false);
        });

        // ── Menu Navigation Callbacks ─────────────────────────────────────────

        $bot->onCallbackQueryData('menu:home', static function (Nutgram $bot) use ($store, $mainMenuKeyboard, $render): void {
            $bot->answerCallbackQuery();
            if (($uid = $bot->userId()) !== null) {
                $store->clearSession($uid);
            }
            /** @var array{key: string, name: string} $shop */
            $shop = $bot->get('shop');
            $render($bot, MessageFormatter::welcomeCard($shop['name']), $mainMenuKeyboard(), true);
        });

        $bot->onCallbackQueryData('menu:help', static function (Nutgram $bot) use ($backHomeKeyboard, $render): void {
            $bot->answerCallbackQuery();
            $render($bot, MessageFormatter::helpCard(), $backHomeKeyboard(), true);
        });

        $bot->onCallbackQueryData('menu:stats', static function (Nutgram $bot) use ($store, $showStats): void {
            $bot->answerCallbackQuery();
            if (($uid = $bot->userId()) !== null) {
                $store->clearSession($uid);
            }
            $showStats($bot, true);
        });

        $bot->onCallbackQueryData('menu:rev:{days}', static function (Nutgram $bot, string $days) use ($store, $showRevenue): void {
            if (!ctype_digit($days)) {
                return;
            }
            $bot->answerCallbackQuery();
            if (($uid = $bot->userId()) !== null) {
                $store->clearSession($uid);
            }
            $showRevenue($bot, (int) $days, true);
        });

        $bot->onCallbackQueryData('menu:top', static function (Nutgram $bot) use ($store, $showTopProducts): void {
            $bot->answerCallbackQuery();
            if (($uid = $bot->userId()) !== null) {
                $store->clearSession($uid);
            }
            $showTopProducts($bot, true);
        });

        $bot->onCallbackQueryData('menu:lowstock', static function (Nutgram $bot) use ($store, $showLowStock): void {
            $bot->answerCallbackQuery();
            if (($uid = $bot->userId()) !== null) {
                $store->clearSession($uid);
            }
            $showLowStock($bot, true);
        });

        $bot->onCallbackQueryData('menu:discounts', static function (Nutgram $bot) use ($store, $showDiscounts): void {
            $bot->answerCallbackQuery();
            if (($uid = $bot->userId()) !== null) {
                $store->clearSession($uid);
            }
            $showDiscounts($bot, true);
        });

        $bot->onCallbackQueryData('menu:orders:{status}:{page}', static function (Nutgram $bot, string $status, string $page) use ($store, $showOrdersPage): void {
            if (!ctype_digit($page)) {
                return;
            }
            $bot->answerCallbackQuery();
            if (($uid = $bot->userId()) !== null) {
                $store->clearSession($uid);
            }
            $showOrdersPage($bot, $status, (int) $page, true);
        });

        $bot->onCallbackQueryData('menu:products:{page}', static function (Nutgram $bot, string $page) use ($store, $showProductsPage): void {
            if (!ctype_digit($page)) {
                return;
            }
            $bot->answerCallbackQuery();
            if (($uid = $bot->userId()) !== null) {
                $store->clearSession($uid);
            }
            $showProductsPage($bot, (int) $page, '', true);
        });

        $bot->onCallbackQueryData('menu:stock', static function (Nutgram $bot) use ($store, $config, $render): void {
            $bot->answerCallbackQuery();
            /** @var array{key: string} $shop */
            $shop = $bot->get('shop');
            if (($uid = $bot->userId()) !== null) {
                $store->setSession($uid, $shop['key'], 'awaiting_product_search', [], $config->confirmTtlSeconds);
            }
            $kb = InlineKeyboardMarkup::make()->addRow(
                InlineKeyboardButton::make('🛍 مرور همه محصولات', callback_data: 'menu:products:1'),
                InlineKeyboardButton::make('🏠 منوی اصلی', callback_data: 'menu:home'),
            );
            $render($bot, MessageFormatter::stockSearchPrompt(), $kb, true);
        });

        // ── Order Details & Status Actions ────────────────────────────────────

        $bot->onCallbackQueryData('ordview:{id}:{status}:{page}', static function (Nutgram $bot, string $id, string $status, string $page) use ($handleOrderDetails): void {
            if (!ctype_digit($id) || !ctype_digit($page)) {
                return;
            }
            $bot->answerCallbackQuery();
            $handleOrderDetails($bot, (int) $id, $status, max(1, (int) $page), true);
        });

        $bot->onCallbackQueryData('order:{id}', static function (Nutgram $bot, string $id) use ($handleOrderDetails): void {
            if (!ctype_digit($id)) {
                return;
            }
            $bot->answerCallbackQuery();
            $handleOrderDetails($bot, (int) $id, 'paid_group', 1, false);
        });

        $bot->onCallbackQueryData('ordact:{id}:{nextStatus}', static function (Nutgram $bot, string $id, string $nextStatus) use ($clientFor, $createActionConfirmCard, $render): void {
            $userId = $bot->userId();
            if ($userId === null || !ctype_digit($id) || !in_array($nextStatus, self::ALLOWED_NEXT_ORDER_STATUSES, true)) {
                $bot->answerCallbackQuery();
                return;
            }
            $bot->answerCallbackQuery();
            /** @var array{key: string} $shop */
            $shop = $bot->get('shop');
            $orderId = (int) $id;

            try {
                $order = $clientFor($bot)->getOrder($orderId);
            } catch (ApiException $e) {
                $render($bot, '❌ <b>خطا در دریافت سفارش</b>' . "\n" . MessageFormatter::e($e->getMessage()), null, true);
                return;
            }

            $orderNum = (string) ($order['order_number'] ?? "#{$orderId}");
            $createActionConfirmCard(
                $bot,
                $userId,
                $shop['key'],
                'order_status',
                [
                    'order_id' => $orderId,
                    'order_number' => $orderNum,
                    'status' => $nextStatus,
                    'tracking_code' => null,
                ],
                MessageFormatter::orderStatusConfirmCard($orderNum, $nextStatus),
                true,
            );
        });

        $bot->onCallbackQueryData('ordtrk:{id}:{targetStatus}', static function (Nutgram $bot, string $id, string $targetStatus) use ($clientFor, $store, $config, $render): void {
            $userId = $bot->userId();
            if ($userId === null || !ctype_digit($id) || !in_array($targetStatus, ['paid', 'processing', 'shipped'], true)) {
                $bot->answerCallbackQuery();
                return;
            }
            $bot->answerCallbackQuery();
            /** @var array{key: string} $shop */
            $shop = $bot->get('shop');
            $orderId = (int) $id;

            try {
                $order = $clientFor($bot)->getOrder($orderId);
            } catch (ApiException $e) {
                $render($bot, '❌ <b>خطا در دریافت سفارش</b>' . "\n" . MessageFormatter::e($e->getMessage()), null, true);
                return;
            }

            $orderNum = (string) ($order['order_number'] ?? "#{$orderId}");
            $store->setSession($userId, $shop['key'], 'awaiting_tracking_code', [
                'order_id' => $orderId,
                'order_number' => $orderNum,
                'status' => $targetStatus,
            ], $config->confirmTtlSeconds);

            $kb = InlineKeyboardMarkup::make()->addRow(
                InlineKeyboardButton::make('🔙 بازگشت به سفارش', callback_data: "ordview:{$orderId}:paid_group:1"),
                InlineKeyboardButton::make('🏠 منوی اصلی', callback_data: 'menu:home'),
            );

            $statusBadge = MessageFormatter::statusBadge($targetStatus);
            $render(
                $bot,
                "📮 <b>ثبت کد رهگیری مرسوله</b>\n━━━━━━━━━━━━━━━━━━\n"
                . '🧾 سفارش: <code>' . MessageFormatter::e($orderNum) . "</code>\n"
                . "📌 وضعیت: <b>{$statusBadge}</b>\n\n"
                . 'کد رهگیری پستی/تیپاکس را ارسال کنید (یا /cancel برای انصراف):',
                $kb,
                true,
            );
        });

        // ── Product Details, Toggle & Variant Stock Callbacks ─────────────────

        $bot->onCallbackQueryData('prod:{id}', static function (Nutgram $bot, string $id) use ($clientFor, $render): void {
            if (!ctype_digit($id)) {
                return;
            }
            $bot->answerCallbackQuery();
            $productId = (int) $id;
            $api = $clientFor($bot);
            $navKb = InlineKeyboardMarkup::make()->addRow(
                InlineKeyboardButton::make('🛍 محصولات', callback_data: 'menu:products:1'),
                InlineKeyboardButton::make('🏠 منوی اصلی', callback_data: 'menu:home'),
            );

            try {
                $product = $api->getProduct($productId);
            } catch (ApiException $e) {
                $render($bot, '❌ <b>خطا در دریافت محصول</b>' . "\n" . MessageFormatter::e($e->getMessage()), $navKb, true);
                return;
            }

            $name = (string) ($product['name'] ?? "محصول #{$productId}");
            $isActive = (int) ($product['is_active'] ?? 1) === 1;
            $variants = is_array($product['variants'] ?? null) ? $product['variants'] : [];
            $activeVariants = array_values(array_filter(
                $variants,
                static fn(array $v): bool => (int) ($v['is_active'] ?? 1) === 1
            ));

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

            $nextActive = $isActive ? 0 : 1;
            $toggleLabel = $isActive ? '🔴 غیرفعال کردن محصول' : '🟢 فعال کردن محصول';
            $keyboard->addRow(
                InlineKeyboardButton::make($toggleLabel, callback_data: "ptoggle:{$productId}:{$nextActive}")
            );
            $keyboard->addRow(
                InlineKeyboardButton::make('🛍 محصولات', callback_data: 'menu:products:1'),
                InlineKeyboardButton::make('🏠 منوی اصلی', callback_data: 'menu:home'),
            );

            $statusTag = $isActive ? '🟢 فعال' : '🔴 غیرفعال';
            $card = MessageFormatter::productVariantsCard($name, count($activeVariants))
                . "\nوضعیت نمایش: <b>{$statusTag}</b>";
            $render($bot, $card, $keyboard, true);
        });

        $bot->onCallbackQueryData('ptoggle:{id}:{nextActive}', static function (Nutgram $bot, string $id, string $nextActive) use ($clientFor, $createActionConfirmCard, $render): void {
            $userId = $bot->userId();
            if ($userId === null || !ctype_digit($id) || !in_array($nextActive, ['0', '1'], true)) {
                $bot->answerCallbackQuery();
                return;
            }
            $bot->answerCallbackQuery();
            /** @var array{key: string} $shop */
            $shop = $bot->get('shop');
            $productId = (int) $id;

            try {
                $product = $clientFor($bot)->getProduct($productId);
            } catch (ApiException $e) {
                $render($bot, '❌ <b>خطا در دریافت محصول</b>' . "\n" . MessageFormatter::e($e->getMessage()), null, true);
                return;
            }

            $name = (string) ($product['name'] ?? "محصول #{$productId}");
            $willBeActive = $nextActive === '1';

            $createActionConfirmCard(
                $bot,
                $userId,
                $shop['key'],
                'product_toggle',
                [
                    'product_id' => $productId,
                    'product_name' => $name,
                    'expected_active' => (int) ($product['is_active'] ?? 1),
                    'target_active' => $willBeActive ? 1 : 0,
                ],
                MessageFormatter::productToggleConfirmCard($name, $willBeActive),
                true,
            );
        });

        $bot->onCallbackQueryData('var:{variantId}:{productId}', static function (Nutgram $bot, string $variantId, string $productId) use ($clientFor, $store, $config, $render): void {
            if (!ctype_digit($variantId) || !ctype_digit($productId)) {
                return;
            }
            $bot->answerCallbackQuery();
            $vid = (int) $variantId;
            $pid = (int) $productId;
            $userId = $bot->userId();
            if ($userId === null || $vid <= 0 || $pid <= 0) {
                return;
            }

            /** @var array{key: string} $shop */
            $shop = $bot->get('shop');
            try {
                $product = $clientFor($bot)->getProduct($pid);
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
                    InlineKeyboardButton::make('🔙 واریانت‌ها', callback_data: "prod:{$pid}"),
                    InlineKeyboardButton::make('🏠 منوی اصلی', callback_data: 'menu:home'),
                );

            $render($bot, MessageFormatter::stockEditPrompt($productName, $variantLabel, $currentQty), $kb, true);
        });

        $bot->onCallbackQueryData('qadj:{newQty}', static function (Nutgram $bot, string $newQty) use ($store, $createStockConfirmCard): void {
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

            $createStockConfirmCard(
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

        // ── Free-text handler (search, tracking code, custom stock qty) ───────

        $bot->onText('{text}', static function (Nutgram $bot, string $text) use ($store, $showProductsPage, $createStockConfirmCard, $createActionConfirmCard, $render): void {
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
                $showProductsPage($bot, 1, $text, false);
                return;
            }

            if ($session['state'] === 'awaiting_tracking_code') {
                $code = trim($text);
                if ($code === '' || mb_strlen($code) > 100) {
                    $render($bot, '⚠️ کد رهگیری باید بین ۱ تا ۱۰۰ کاراکتر باشد.', null, false);
                    return;
                }
                $p = $session['payload'];
                $store->clearSession($userId);
                $createActionConfirmCard(
                    $bot,
                    $userId,
                    $shop['key'],
                    'order_status',
                    [
                        'order_id' => (int) $p['order_id'],
                        'order_number' => (string) $p['order_number'],
                        'status' => (string) $p['status'],
                        'tracking_code' => $code,
                    ],
                    MessageFormatter::orderStatusConfirmCard((string) $p['order_number'], (string) $p['status'], $code),
                    false,
                );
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

            $createStockConfirmCard(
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

        // ── One-time Stock Confirmations ──────────────────────────────────────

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
            $doneKb = InlineKeyboardMarkup::make()->addRow(
                InlineKeyboardButton::make('⚠️ کم‌موجودی‌ها', callback_data: 'menu:lowstock'),
                InlineKeyboardButton::make('🔍 جستجوی دیگر', callback_data: 'menu:stock'),
            )->addRow(
                InlineKeyboardButton::make('🏠 منوی اصلی', callback_data: 'menu:home'),
            );

            try {
                $updated = $clientFor($bot)->updateVariantStock(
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

            if ($store->consumeConfirmation($token, $userId, $shop['key']) === null) {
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

        // ── One-time Action Confirmations (order status / tracking / toggle) ──

        $bot->onCallbackQueryData('actok:{token}', static function (Nutgram $bot, string $token) use ($clientFor, $store, $render): void {
            $userId = $bot->userId();
            if ($userId === null) {
                $bot->answerCallbackQuery();
                return;
            }
            /** @var array{key: string} $shop */
            $shop = $bot->get('shop');

            $action = $store->consumeActionConfirmation($token, $userId, $shop['key']);
            if ($action === null) {
                $bot->answerCallbackQuery(text: '⚠️ این تایید قبلاً استفاده شده یا منقضی شده است.', show_alert: true);
                return;
            }

            $bot->answerCallbackQuery(text: '⏳ در حال اعمال تغییر...');
            $p = $action['payload'];
            $api = $clientFor($bot);

            try {
                if ($action['action_type'] === 'order_status') {
                    $orderId = (int) ($p['order_id'] ?? 0);
                    $status = (string) ($p['status'] ?? '');
                    $tracking = isset($p['tracking_code']) && $p['tracking_code'] !== null ? (string) $p['tracking_code'] : null;
                    $api->updateOrderStatus($orderId, $status, $tracking);

                    $kb = InlineKeyboardMarkup::make()->addRow(
                        InlineKeyboardButton::make('🧾 مشاهده سفارش', callback_data: "ordview:{$orderId}:paid_group:1"),
                        InlineKeyboardButton::make('🏠 منوی اصلی', callback_data: 'menu:home'),
                    );
                    $extra = $tracking !== null ? "\n📮 کد رهگیری: <code>" . MessageFormatter::e($tracking) . '</code>' : '';
                    $render(
                        $bot,
                        "✅ <b>سفارش به‌روزرسانی شد</b>\n━━━━━━━━━━━━━━━━━━\n"
                        . '🧾 شماره: <code>' . MessageFormatter::e((string) ($p['order_number'] ?? "#{$orderId}")) . "</code>\n"
                        . '📌 وضعیت جدید: <b>' . MessageFormatter::statusBadge($status) . "</b>{$extra}",
                        $kb,
                        true,
                    );
                } elseif ($action['action_type'] === 'product_toggle') {
                    $productId = (int) ($p['product_id'] ?? 0);
                    $expectedActive = (int) ($p['expected_active'] ?? 1);
                    $current = $api->getProduct($productId);
                    if ((int) ($current['is_active'] ?? 1) !== $expectedActive) {
                        $kb = InlineKeyboardMarkup::make()->addRow(
                            InlineKeyboardButton::make('📦 مشاهده محصول', callback_data: "prod:{$productId}"),
                            InlineKeyboardButton::make('🏠 منوی اصلی', callback_data: 'menu:home'),
                        );
                        $render($bot, '⚠️ <b>وضعیت این محصول قبلاً تغییر کرده بود؛ تغییری اعمال نشد.</b>', $kb, true);
                        return;
                    }
                    $updated = $api->toggleProductActive($productId);
                    $nowActive = (int) ($updated['is_active'] ?? 0) === 1;
                    $kb = InlineKeyboardMarkup::make()->addRow(
                        InlineKeyboardButton::make('📦 مشاهده محصول', callback_data: "prod:{$productId}"),
                        InlineKeyboardButton::make('🏠 منوی اصلی', callback_data: 'menu:home'),
                    );
                    $render(
                        $bot,
                        "✅ <b>وضعیت محصول تغییر کرد</b>\n━━━━━━━━━━━━━━━━━━\n"
                        . '📦 محصول: <b>' . MessageFormatter::e((string) ($p['product_name'] ?? "#{$productId}")) . "</b>\n"
                        . '🔄 وضعیت جدید: <b>' . ($nowActive ? '🟢 فعال' : '🔴 غیرفعال') . '</b>',
                        $kb,
                        true,
                    );
                }
            } catch (ApiException $e) {
                $kb = InlineKeyboardMarkup::make()->addRow(
                    InlineKeyboardButton::make('🏠 منوی اصلی', callback_data: 'menu:home')
                );
                $render($bot, '❌ <b>خطا در اعمال تغییر</b>' . "\n" . MessageFormatter::e($e->getMessage()), $kb, true);
            }
        });

        $bot->onCallbackQueryData('actno:{token}', static function (Nutgram $bot, string $token) use ($store, $render): void {
            $userId = $bot->userId();
            if ($userId === null) {
                $bot->answerCallbackQuery();
                return;
            }
            /** @var array{key: string} $shop */
            $shop = $bot->get('shop');
            if ($store->consumeActionConfirmation($token, $userId, $shop['key']) === null) {
                $bot->answerCallbackQuery(text: '⚠️ این درخواست قبلاً پردازش یا منقضی شده است.', show_alert: true);
                return;
            }
            $bot->answerCallbackQuery(text: 'لغو شد.');
            $kb = InlineKeyboardMarkup::make()->addRow(
                InlineKeyboardButton::make('🏠 منوی اصلی', callback_data: 'menu:home')
            );
            $render($bot, '❌ <b>عملیات لغو شد.</b>', $kb, true);
        });

        return $bot;
    }
}
