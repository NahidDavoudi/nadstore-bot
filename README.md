# NadStore Telegram Management Bot (MVP)

ربات مدیریت فروشگاه‌های NadStore برای مالکان فروشگاه (PHP + Nutgram + MySQL).

## راه‌اندازی روی هاست اشتراکی (cPanel — بدون SSH)

۱. یک دیتابیس MySQL و یک کاربر در **cPanel → MySQL Databases** بسازید و دسترسی `ALL PRIVILEGES` بدهید.

۲. در **phpMyAdmin** همان دیتابیس را انتخاب کنید و فایل `database/schema.sql` را **Import** کنید.

۳. داخل همان phpMyAdmin (تب **SQL**) فروشگاه و شناسه تلگرام مالک را ثبت کنید:
```sql
INSERT INTO `shops` (`shop_key`, `name`, `api_base`, `api_token`, `is_active`, `created_at`, `updated_at`)
VALUES ('meow', 'meow', 'https://nadstore.ir', 'PUT_YOUR_SERVICE_TOKEN_HERE', 1, UNIX_TIMESTAMP(), UNIX_TIMESTAMP())
ON DUPLICATE KEY UPDATE
    `name` = VALUES(`name`),
    `api_base` = VALUES(`api_base`),
    `api_token` = VALUES(`api_token`),
    `is_active` = VALUES(`is_active`),
    `updated_at` = VALUES(`updated_at`);

INSERT INTO `allowed_users` (`telegram_user_id`, `shop_key`, `created_at`)
VALUES (7958508995, 'meow', UNIX_TIMESTAMP())
ON DUPLICATE KEY UPDATE
    `shop_key` = VALUES(`shop_key`);
```

۴. فایل `.env` را از روی `.env.example` پر کنید (`TELEGRAM_BOT_TOKEN`, `DB_HOST`, `DB_NAME`, `DB_USER`, `DB_PASS`).

۵. برای اعلان سفارش‌های پرداخت‌شده جدید، در **cPanel → Cron Jobs** (هر ۱ دقیقه) اضافه کنید:
```bash
cd /home/nadclou1/public_html/nadstore/bin && php poll.php --once
```
(اگر PHP پیش‌فرض CLI نسخه 8.1 است، از مسیر PHP 8.3/8.4 هاست استفاده کنید.)

## تست خودکار (با MySQL محلی)
```bash
cd tests
DB_HOST=127.0.0.1 DB_PORT=3306 DB_NAME=nadbot_test DB_USER=root DB_PASS=secret php run.php
```
