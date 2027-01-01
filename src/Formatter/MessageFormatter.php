<?php

declare(strict_types=1);

namespace NadBot\Formatter;

final class MessageFormatter
{
    private const DIVIDER = '━━━━━━━━━━━━━━━━━━';

    private const STATUS_META = [
        'pending_payment' => ['emoji' => '🟡', 'label' => 'در انتظار پرداخت'],
        'paid'            => ['emoji' => '✅', 'label' => 'پرداخت‌شده'],
        'payment_failed'  => ['emoji' => '❌', 'label' => 'پرداخت ناموفق'],
        'processing'      => ['emoji' => '⚙️', 'label' => 'در حال پردازش'],
        'shipped'         => ['emoji' => '🚚', 'label' => 'ارسال‌شده'],
        'delivered'       => ['emoji' => '📦', 'label' => 'تحویل‌شده'],
        'cancelled'       => ['emoji' => '🚫', 'label' => 'لغو‌شده'],
        'expired'         => ['emoji' => '⌛', 'label' => 'منقضی‌شده'],
    ];

    public static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function money(int|float|string $toman): string
    {
        return number_format((int) round((float) $toman)) . ' تومان';
    }

    public static function statusLabel(string $status): string
    {
        return self::STATUS_META[$status]['label'] ?? $status;
    }

    public static function statusBadge(string $status): string
    {
        $meta = self::STATUS_META[$status] ?? ['emoji' => '•', 'label' => $status];
        return "{$meta['emoji']} {$meta['label']}";
    }

    public static function stockDot(int $qty): string
    {
        return match (true) {
            $qty <= 0 => '🔴',
            $qty <= 5 => '🟡',
            default   => '🟢',
        };
    }

    public static function welcomeCard(string $shopName): string
    {
        $shop = self::e($shopName);
        return implode("\n", [
            "🏪 <b>پنل مدیریت فروشگاه {$shop}</b>",
            self::DIVIDER,
            'همه امکانات مدیریت سریع فروشگاه در یک جا:',
            '',
            '📊 <b>آمار و داشبورد</b> — فروش امروز، ماه جاری و وضعیت سفارش‌ها',
            '📈 <b>گزارش فروش</b> — نمودار درآمد ۷ یا ۳۰ روز اخیر',
            '📦 <b>سفارش‌ها</b> — فیلتر وضعیت، جزئیات، کد رهگیری و تغییر وضعیت',
            '⚠️ <b>کم‌موجودی‌ها</b> — لیست اقلام رو به اتمام با ویرایش سریع',
            '🛍 <b>محصولات و موجودی</b> — مرور، فعال/غیرفعال‌سازی و تغییر موجودی',
            '🏆 <b>پرفروش‌ترین‌ها</b> & 🏷 <b>تخفیف‌های فعال</b>',
        ]);
    }

    public static function helpCard(): string
    {
        return implode("\n", [
            '❓ <b>راهنمای سریع ربات</b>',
            self::DIVIDER,
            '• <b>/start</b> — منوی اصلی شیشه‌ای',
            '• <b>/stats</b> — آمار لحظه‌ای فروشگاه',
            '• <b>/revenue</b> — نمودار فروش ۷/۳۰ روزه',
            '• <b>/orders</b> — مدیریت و فیلتر سفارش‌ها',
            '• <b>/lowstock</b> — محصولات کم‌موجودی',
            '• <b>/products</b> — مرور و فعال/غیرفعال کردن محصولات',
            '• <b>/stock نام محصول</b> — جستجو و ویرایش موجودی',
            '• <b>/top</b> — پرفروش‌ترین محصولات',
            '• <b>/discounts</b> — کدهای تخفیف فعال',
            '• <b>/cancel</b> — لغو عملیات فعلی',
            '',
            '💡 <i>روی شماره‌سفارش، تلفن و کد رهگیری بزنید تا سریع کپی شود.</i>',
            '🔒 <i>تمام تغییرات موجودی، وضعیت سفارش و محصول با تایید یک‌بارمصرف انجام می‌شوند.</i>',
        ]);
    }

    /**
     * @param array<string, mixed> $order
     */
    public static function newPaidOrderAlert(string $shopName, array $order): string
    {
        $shop     = self::e($shopName);
        $num      = self::e((string) ($order['order_number'] ?? ('#' . ($order['id'] ?? ''))));
        $customer = self::e((string) ($order['customer_name'] ?? $order['user_name'] ?? 'نامشخص'));
        $phone    = self::e(trim((string) ($order['customer_phone'] ?? '')));
        $total    = self::money($order['total_amount'] ?? 0);
        $badge    = self::statusBadge((string) ($order['status'] ?? 'paid'));
        $paidAt   = self::e(trim((string) ($order['paid_at'] ?? $order['created_at'] ?? '')));

        $lines = [
            "🔔 <b>سفارش پرداخت‌شده جدید!</b>",
            "🏪 فروشگاه: <b>{$shop}</b>",
            self::DIVIDER,
            "🧾 شماره سفارش: <code>{$num}</code>",
            "📌 وضعیت: <b>{$badge}</b>",
            "👤 مشتری: <b>{$customer}</b>" . ($phone !== '' ? "\n📞 تماس: <code>{$phone}</code>" : ''),
            "💰 مبلغ کل: <b>{$total}</b>",
        ];

        if ($paidAt !== '') {
            $lines[] = "🕒 زمان پرداخت: <code>{$paidAt}</code>";
        }

        return implode("\n", $lines);
    }

    /**
     * @param array<string, mixed> $order
     */
    public static function orderDetails(array $order): string
    {
        $num      = self::e((string) ($order['order_number'] ?? ('#' . ($order['id'] ?? ''))));
        $badge    = self::statusBadge((string) ($order['status'] ?? ''));
        $customer = self::e((string) ($order['customer_name'] ?? 'نامشخص'));
        $phone    = self::e(trim((string) ($order['customer_phone'] ?? '—')));
        $address  = self::e(trim((string) ($order['shipping_address'] ?? '—')));
        $total    = self::money($order['total_amount'] ?? 0);
        $paidAt   = self::e(trim((string) ($order['paid_at'] ?? '—')));
        $tracking = self::e(trim((string) ($order['tracking_code'] ?? '')));

        $lines = [
            "🧾 <b>جزئیات سفارش <code>{$num}</code></b>",
            self::DIVIDER,
            "📌 وضعیت: <b>{$badge}</b>",
            "💰 مبلغ کل: <b>{$total}</b>",
            "🕒 زمان پرداخت: <code>{$paidAt}</code>",
        ];

        if ($tracking !== '') {
            $lines[] = "📮 کد رهگیری: <code>{$tracking}</code>";
        }

        $lines[] = '';
        $lines[] = '👤 <b>اطلاعات گیرنده</b>';
        $lines[] = "• نام: {$customer}";
        $lines[] = "• تلفن: <code>{$phone}</code>";
        $lines[] = "• آدرس: {$address}";

        $items = is_array($order['items'] ?? null) ? $order['items'] : [];
        if ($items !== []) {
            $lines[] = '';
            $lines[] = '🛍 <b>اقلام سفارش (' . count($items) . ')</b>';
            foreach ($items as $item) {
                $title   = self::e((string) ($item['product_name'] ?? $item['title'] ?? 'محصول'));
                $variant = self::e(trim((string) ($item['variant_label'] ?? $item['variant_title'] ?? '')));
                $qty     = (int) ($item['quantity'] ?? 1);
                $price   = self::money($item['price'] ?? 0);
                $label   = $variant !== '' ? "{$title} <i>({$variant})</i>" : $title;
                $lines[] = "• {$label}\n   └ تعداد: <b>{$qty}</b> × {$price}";
            }
        }

        $notes = trim((string) ($order['notes'] ?? ''));
        if ($notes !== '') {
            $lines[] = '';
            $lines[] = '📝 <b>یادداشت مشتری:</b> ' . self::e($notes);
        }

        return implode("\n", $lines);
    }

    public static function stockSearchPrompt(): string
    {
        return implode("\n", [
            '🔍 <b>جستجو و ویرایش موجودی</b>',
            self::DIVIDER,
            'نام محصول را ارسال کنید (مثلاً: <code>کیف</code>)',
            '',
            '<i>یا از دستور /stock نام محصول استفاده کنید.</i>',
        ]);
    }

    public static function productVariantsCard(string $productName, int $activeCount): string
    {
        $name = self::e($productName);
        return implode("\n", [
            "📦 <b>{$name}</b>",
            self::DIVIDER,
            "تعداد واریانت‌های فعال: <b>{$activeCount}</b>",
            'برای تغییر موجودی، یکی از واریانت‌های زیر را انتخاب کنید:',
        ]);
    }

    public static function stockEditPrompt(string $productName, string $variantLabel, int $currentQty): string
    {
        $name  = self::e($productName);
        $label = self::e($variantLabel);
        $dot   = self::stockDot($currentQty);

        return implode("\n", [
            '✏️ <b>ویرایش موجودی محصول</b>',
            self::DIVIDER,
            "📦 محصول: <b>{$name}</b>",
            "🏷 واریانت: <b>{$label}</b>",
            "{$dot} موجودی فعلی: <code>{$currentQty}</code>",
            '',
            'مقدار جدید را به‌صورت <b>عدد صحیح</b> بفرستید',
            'یا از دکمه‌های سریع زیر استفاده کنید:',
        ]);
    }

    public static function stockConfirmCard(
        string $productName,
        string $variantLabel,
        int $expectedQty,
        int $newQty,
    ): string {
        $name  = self::e($productName);
        $label = self::e($variantLabel);
        $diff  = $newQty - $expectedQty;
        $delta = match (true) {
            $diff > 0 => "🔺 <b>+{$diff}</b> افزایش",
            $diff < 0 => "🔻 <b>{$diff}</b> کاهش",
            default   => '➖ <b>بدون تغییر</b>',
        };

        return implode("\n", [
            '⚠️ <b>تایید نهایی تغییر موجودی</b>',
            self::DIVIDER,
            "📦 محصول: <b>{$name}</b>",
            "🏷 واریانت: <b>{$label}</b>",
            '',
            "🔄 تغییر: <code>{$expectedQty}</code>  ⟵  <code>{$newQty}</code>",
            "📊 اختلاف: {$delta}",
            '',
            'آیا مطمئن هستید؟',
        ]);
    }

    public static function stockUpdatedCard(string $productName, string $variantLabel, int $finalQty): string
    {
        $name  = self::e($productName);
        $label = self::e($variantLabel);
        $dot   = self::stockDot($finalQty);

        return implode("\n", [
            '✅ <b>موجودی با موفقیت ذخیره شد</b>',
            self::DIVIDER,
            "📦 محصول: <b>{$name}</b>",
            "🏷 واریانت: <b>{$label}</b>",
            "{$dot} موجودی جدید: <code>{$finalQty}</code>",
        ]);
    }

    public static function stockConflictCard(): string
    {
        return implode("\n", [
            '⚠️ <b>تداخل موجودی — ذخیره نشد!</b>',
            self::DIVIDER,
            'موجودی این محصول پس از نمایش به شما (مثلاً با ثبت سفارش جدید) تغییر کرده است.',
            'برای جلوگیری از بازنویسی اشتباه، تغییری اعمال نشد.',
            '',
            'لطفاً دوباره محصول را جستجو کنید تا موجودی واقعی را ببینید.',
        ]);
    }

    /**
     * @param array<string, mixed> $stats
     */
    public static function dashboardStatsCard(string $shopName, array $stats): string
    {
        $shop = self::e($shopName);
        $totalRev = self::money($stats['total_revenue'] ?? 0);
        $monthRev = self::money($stats['revenue_this_month'] ?? 0);
        $paidCount = (int) ($stats['paid_orders_count'] ?? 0);
        $pendingCount = (int) ($stats['pending_orders'] ?? 0);
        $totalOrders = (int) ($stats['total_orders'] ?? 0);
        $ordersToday = (int) ($stats['orders_today'] ?? 0);
        $usersTotal = (int) ($stats['total_users'] ?? 0);
        $usersToday = (int) ($stats['new_users_today'] ?? 0);
        $products = (int) ($stats['total_products'] ?? 0);
        $lowStock = (int) ($stats['low_stock_items'] ?? 0);

        $lines = [
            "📊 <b>آمار لحظه‌ای {$shop}</b>",
            self::DIVIDER,
            "💰 درآمد کل: <b>{$totalRev}</b>",
            "📅 درآمد این ماه: <b>{$monthRev}</b>",
            '',
            '📦 <b>سفارش‌ها</b>',
            "• سفارش‌های امروز: <code>{$ordersToday}</code>",
            "• پرداخت‌شده (فعال): <code>{$paidCount}</code>",
            "• در انتظار پرداخت: <code>{$pendingCount}</code>",
            "• کل سفارش‌ها: <code>{$totalOrders}</code>",
            '',
            '🏪 <b>وضعیت فروشگاه</b>',
            "• محصولات فعال: <code>{$products}</code>",
            "• اقلام کم‌موجودی: <code>{$lowStock}</code>",
            "• کاربران فعال: <code>{$usersTotal}</code> (امروز: <code>+{$usersToday}</code>)",
        ];

        $statusMap = is_array($stats['order_status'] ?? null) ? $stats['order_status'] : [];
        if ($statusMap !== []) {
            $lines[] = '';
            $lines[] = '📌 <b>تفکیک وضعیت سفارش‌ها</b>';
            foreach ($statusMap as $st => $cnt) {
                $badge = self::statusBadge((string) $st);
                $lines[] = "• {$badge}: <code>" . (int) $cnt . '</code>';
            }
        }

        return implode("\n", $lines);
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     */
    public static function revenueChartCard(int $days, array $rows): string
    {
        $lines = [
            "📈 <b>گزارش فروش {$days} روز اخیر</b>",
            self::DIVIDER,
        ];

        if ($rows === []) {
            $lines[] = '📭 در این بازه زمانی سفارش پرداخت‌شده‌ای ثبت نشده است.';
            return implode("\n", $lines);
        }

        $maxRev = 1;
        $totalRev = 0;
        $totalOrders = 0;
        foreach ($rows as $row) {
            $rev = (int) round((float) ($row['revenue'] ?? 0));
            $maxRev = max($maxRev, $rev);
            $totalRev += $rev;
            $totalOrders += (int) ($row['order_count'] ?? 0);
        }

        $lines[] = '💰 جمع بازه: <b>' . self::money($totalRev) . "</b>  |  📦 <b>{$totalOrders}</b> سفارش";
        $lines[] = '';

        foreach (array_slice($rows, -12) as $row) {
            $date = self::e((string) ($row['date'] ?? ''));
            $rev = (int) round((float) ($row['revenue'] ?? 0));
            $cnt = (int) ($row['order_count'] ?? 0);
            $filled = (int) max(1, round(($rev / $maxRev) * 10));
            $bar = str_repeat('█', $filled) . str_repeat('░', max(0, 10 - $filled));
            $lines[] = "<code>{$date}</code> {$bar}\n   └ <b>" . self::money($rev) . "</b> ({$cnt} سفارش)";
        }

        return implode("\n", $lines);
    }

    /**
     * @param array<int, array<string, mixed>> $products
     */
    public static function topProductsCard(array $products): string
    {
        $lines = [
            '🏆 <b>پرفروش‌ترین محصولات</b>',
            self::DIVIDER,
        ];

        if ($products === []) {
            $lines[] = '📭 هنوز آمار فروشی ثبت نشده است.';
            return implode("\n", $lines);
        }

        $medals = ['🥇', '🥈', '🥉'];
        foreach (array_values($products) as $idx => $p) {
            $rank = $medals[$idx] ?? '•';
            $name = self::e((string) ($p['name'] ?? 'محصول'));
            $sold = (int) ($p['total_sold'] ?? 0);
            $rev = self::money($p['total_revenue'] ?? 0);
            $lines[] = "{$rank} <b>{$name}</b>\n   └ فروش: <code>{$sold}</code> عدد  |  {$rev}";
        }

        return implode("\n", $lines);
    }

    /**
     * @param array<int, array<string, mixed>> $items
     */
    public static function lowStockCard(array $items, int $threshold): string
    {
        $lines = [
            "⚠️ <b>محصولات کم‌موجودی (≤ {$threshold})</b>",
            self::DIVIDER,
        ];

        if ($items === []) {
            $lines[] = '🎉 عالی! هیچ محصول کم‌موجودی وجود ندارد.';
            return implode("\n", $lines);
        }

        $lines[] = 'تعداد موارد نیازمند شارژ: <b>' . count($items) . '</b>';
        $lines[] = '👇 برای ویرایش سریع موجودی روی هر مورد بزنید:';
        return implode("\n", $lines);
    }

    /**
     * @param array<int, array<string, mixed>> $discounts
     */
    public static function activeDiscountsCard(array $discounts): string
    {
        $lines = [
            '🏷 <b>کدهای تخفیف فعال</b>',
            self::DIVIDER,
        ];

        if ($discounts === []) {
            $lines[] = '📭 در حال حاضر کد تخفیف فعالی وجود ندارد.';
            return implode("\n", $lines);
        }

        foreach ($discounts as $d) {
            $code = self::e((string) ($d['code'] ?? ''));
            $type = (string) ($d['type'] ?? 'percent');
            $val = (int) ($d['value'] ?? 0);
            $valLabel = $type === 'percent' ? "{$val}٪" : self::money($val);
            $used = (int) ($d['used_count'] ?? 0);
            $max = $d['max_uses'] !== null ? (int) $d['max_uses'] : null;
            $usageLabel = $max !== null ? "{$used} / {$max}" : "{$used} / ∞";
            $validTo = self::e((string) ($d['valid_to'] ?? '—'));

            $lines[] = "• <code>{$code}</code> — <b>{$valLabel}</b>\n   └ مصرف: <code>{$usageLabel}</code>  |  انقضا: <code>{$validTo}</code>";
        }

        return implode("\n", $lines);
    }

    public static function orderStatusConfirmCard(
        string $orderNumber,
        string $newStatus,
        ?string $trackingCode = null,
    ): string {
        $num = self::e($orderNumber);
        $badge = self::statusBadge($newStatus);

        $lines = [
            '⚠️ <b>تایید تغییر وضعیت سفارش</b>',
            self::DIVIDER,
            "🧾 سفارش: <code>{$num}</code>",
            "📌 وضعیت جدید: <b>{$badge}</b>",
        ];

        if ($trackingCode !== null && trim($trackingCode) !== '') {
            $lines[] = '📮 کد رهگیری: <code>' . self::e(trim($trackingCode)) . '</code>';
        }

        $lines[] = '';
        $lines[] = 'آیا این تغییر را تایید می‌کنید؟';
        return implode("\n", $lines);
    }

    public static function productToggleConfirmCard(string $productName, bool $willBeActive): string
    {
        $name = self::e($productName);
        $target = $willBeActive ? '🟢 فعال (نمایش در فروشگاه)' : '🔴 غیرفعال (مخفی از فروشگاه)';

        return implode("\n", [
            '⚠️ <b>تایید تغییر وضعیت محصول</b>',
            self::DIVIDER,
            "📦 محصول: <b>{$name}</b>",
            "🔄 وضعیت جدید: <b>{$target}</b>",
            '',
            'آیا مطمئن هستید؟',
        ]);
    }
}
