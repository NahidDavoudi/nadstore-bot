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
            'به ربات مدیریت سفارش‌ها و موجودی خوش آمدید.',
            'از دکمه‌های شیشه‌ای زیر برای کار سریع استفاده کنید:',
            '',
            '• <b>سفارش‌های پرداخت‌شده:</b> لیست و جزئیات کامل سفارش‌ها',
            '• <b>مدیریت موجودی:</b> جستجوی محصول و تغییر ایمن موجودی',
            '• <b>اعلان خودکار:</b> هر سفارش پرداخت‌شده جدید بلافاصله پیام می‌شود',
        ]);
    }

    public static function helpCard(): string
    {
        return implode("\n", [
            '❓ <b>راهنمای سریع ربات</b>',
            self::DIVIDER,
            '• <b>/start</b> — نمایش منوی اصلی',
            '• <b>/orders</b> — لیست آخرین سفارش‌های پرداخت‌شده',
            '• <b>/stock نام محصول</b> — جستجو و ویرایش موجودی',
            '• <b>/cancel</b> — لغو عملیات فعلی',
            '',
            '💡 <i>نکته: روی شماره‌سفارش و شماره‌موبایل در جزئیات سفارش بزنید تا سریع کپی شود.</i>',
            '🔒 <i>هر تغییر موجودی با بررسی اتمیک و یک دکمه تایید یک‌بارمصرف انجام می‌شود.</i>',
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
}
