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

۲. در `.env` همین ربات فقط تنظیمات ربات را بگذارید:
- `TELEGRAM_BOT_TOKEN`
- `BOT_STATE_DB` (پیش‌فرض: `storage/bot_state.sqlite`)

۳. فروشگاه و کاربر مجاز را در دیتابیس SQLite ثبت کنید (از داخل پوشه `bin/`):
```bash
cd bin
php manage.php shop:add meow meow https://nadstore.ir <BOT_SERVICE_TOKEN>
php manage.php user:add 7958508995 meow
php manage.php shop:list
php manage.php user:list
```

۴. اجرا (از داخل پوشه `bin/` یا `tests/` به‌خاطر مسیرهای نسبی `..`):
```bash
cd tests && php run.php   # تست‌های خودکار auth، ضدتکرار، پولینگ و موجودی
cd bin && php bot.php     # اجرای ربات در حالت Long Polling
cd bin && php poll.php --once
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
