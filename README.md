# NadStore Telegram Management Bot (MVP)

ربات مدیریت فروشگاه‌های NadStore برای مالکان فروشگاه (PHP 8.1+ و Nutgram). یک کلاینت نازک است که به API هر فروشگاه با توکن سرویس مجزا متصل می‌شود.

## پیش‌نیازها
- PHP 8.1+ با افزونه‌های `json`, `pdo`, `pdo_sqlite`, `curl`
- Composer

## راه‌اندازی محلی (Long Polling)

```bash
composer install
cp .env.example .env
```

۱. روی بک‌اند فروشگاه یک توکن سرویس تولید کنید و **فقط هش SHA-256** آن را در `.env` بک‌اند بگذارید:
```bash
TOKEN=$(openssl rand -hex 32)
printf %s "$TOKEN" | sha256sum   # مقدار خروجی -> BOT_SERVICE_TOKEN_HASH در بک‌اند
```

۲. در `.env` همین ربات تنظیم کنید:
- `TELEGRAM_BOT_TOKEN`
- `TELEGRAM_ALLOWED_USERS_JSON` (مثلاً `{"123456789":"pilot"}`)
- `SHOP_PILOT_NAME`, `SHOP_PILOT_API_BASE`, `SHOP_PILOT_API_TOKEN` (مقدار خام `$TOKEN`)

۳. اجرا:
```bash
php tests/run.php       # تست‌های خودکار auth، ضدتکرار، پولینگ و موجودی
php bin/bot.php         # اجرای ربات در حالت Long Polling
php bin/poll.php --once # یک دور پولینگ سفارش‌های پرداخت‌شده (بار اول فقط seed می‌کند)
```

## استقرار تولید (Webhook)
- فایل `public/webhook.php` را با HTTPS در دسترس قرار دهید.
- `TELEGRAM_WEBHOOK_SECRET` را در `.env` ست کنید و webhook را با همان `secret_token` در تلگرام ثبت کنید.
- `php bin/poll.php` را با cron (هر ۱ دقیقه با `--once`) یا سرویس supervisor/systemd اجرا کنید.
- فایل `storage/bot_state.sqlite` را خارج از webroot و در مسیر پایدار نگه دارید.

## ابطال توکن
برای قطع فوری دسترسی ربات به یک فروشگاه، در `.env` آن فروشگاه مقدار زیر را بگذارید:
```env
BOT_SERVICE_TOKEN_REVOKED=true
```
