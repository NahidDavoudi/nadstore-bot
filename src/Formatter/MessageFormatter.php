<?php

declare(strict_types=1);

namespace NadBot\Formatter;

final class MessageFormatter
{
    private const STATUS_LABELS = [
        'pending_payment' => 'در انتظار پرداخت',
        'paid' => 'پرداخت‌شده',
        'payment_failed' => 'پرداخت ناموفق',
        'processing' => 'در حال پردازش',
        'shipped' => 'ارسال‌شده',
        'delivered' => 'تحویل‌شده',
        'cancelled' => 'لغو‌شده',
        'expired' => 'منقضی‌شده',
    ];

    public static function money(int|float|string $toman): string
    {
        return number_format((int) round((float) $toman)) . ' تومان';
    }

    public static function statusLabel(string $status): string
    {
        return self::STATUS_LABELS[$status] ?? $status;
    }

    /**
     * @param array<string, mixed> $order
     */
    public static function newPaidOrderAlert(string $shopName, array $order): string
    {
        $num = (string) ($order['order_number'] ?? ('#' . ($order['id'] ?? '')));
        $customer = (string) ($order['customer_name'] ?? $order['user_name'] ?? 'نامشخص');
        $phone = (string) ($order['customer_phone'] ?? '');
        $total = self::money($order['total_amount'] ?? 0);
        $status = self::statusLabel((string) ($order['status'] ?? 'paid'));
        $paidAt = (string) ($order['paid_at'] ?? $order['created_at'] ?? '');

        $lines = [
            "سفارش پرداخت‌شده جدید — {$shopName}",
            "شماره سفارش: {$num}",
            "وضعیت: {$status}",
            "مشتری: {$customer}" . ($phone !== '' ? " ({$phone})" : ''),
            "مبلغ کل: {$total}",
        ];
        if ($paidAt !== '') {
            $lines[] = "زمان پرداخت: {$paidAt}";
        }
        return implode("\n", $lines);
    }

    /**
     * @param array<string, mixed> $order
     */
    public static function orderDetails(array $order): string
    {
        $num = (string) ($order['order_number'] ?? ('#' . ($order['id'] ?? '')));
        $status = self::statusLabel((string) ($order['status'] ?? ''));
        $customer = (string) ($order['customer_name'] ?? 'نامشخص');
        $phone = (string) ($order['customer_phone'] ?? '—');
        $address = (string) ($order['shipping_address'] ?? '—');
        $total = self::money($order['total_amount'] ?? 0);
        $paidAt = (string) ($order['paid_at'] ?? '—');

        $lines = [
            "جزئیات سفارش {$num}",
            "وضعیت: {$status}",
            "مشتری: {$customer}",
            "تلفن: {$phone}",
            "آدرس: {$address}",
            "مبلغ کل: {$total}",
            "زمان پرداخت: {$paidAt}",
        ];

        $items = is_array($order['items'] ?? null) ? $order['items'] : [];
        if ($items !== []) {
            $lines[] = '';
            $lines[] = 'اقلام سفارش:';
            foreach ($items as $item) {
                $title = (string) ($item['product_name'] ?? $item['title'] ?? 'محصول');
                $variant = trim((string) ($item['variant_label'] ?? $item['variant_title'] ?? ''));
                $qty = (int) ($item['quantity'] ?? 1);
                $price = self::money($item['price'] ?? 0);
                $label = $variant !== '' ? "{$title} ({$variant})" : $title;
                $lines[] = "• {$label} × {$qty} — {$price}";
            }
        }

        if (!empty($order['notes'])) {
            $lines[] = '';
            $lines[] = 'یادداشت: ' . (string) $order['notes'];
        }

        return implode("\n", $lines);
    }
}
