<?php

declare(strict_types=1);

namespace NadBot\Logging;

use Monolog\Formatter\LineFormatter;
use Monolog\Handler\RotatingFileHandler;
use Monolog\Handler\StreamHandler;
use Monolog\Level;
use Monolog\Logger as MonologLogger;

final class BotLogger
{
    /** @var array<string, MonologLogger> */
    private static array $instances = [];
    private static ?string $logPath = null;
    private static bool $isDev = false;

    private const REDACTED_KEYS = [
        'authorization',
        'token',
        'api_token',
        'bot_token',
        'telegram_bot_token',
        'telegram_webhook_secret',
        'x-telegram-bot-api-secret-token',
        'secret',
        'password',
        'cookie',
        'set-cookie',
    ];

    public static function boot(?string $logPath = null, ?string $appEnv = null): void
    {
        self::$logPath = $logPath ?? dirname(__DIR__, 2) . '/storage/logs';
        $env = $appEnv ?? (string) (getenv('APP_ENV') ?: ($_ENV['APP_ENV'] ?? 'production'));
        self::$isDev = strtolower(trim($env)) === 'development';

        if (!is_dir(self::$logPath)) {
            mkdir(self::$logPath, 0755, true);
        }
        self::$instances = [];
    }

    public static function isDev(): bool
    {
        return self::$isDev;
    }

    public static function get(string $channel = 'bot'): MonologLogger
    {
        if (isset(self::$instances[$channel])) {
            return self::$instances[$channel];
        }

        if (self::$logPath === null) {
            self::boot();
        }

        $logger = new MonologLogger($channel);
        $formatter = new LineFormatter(
            "[%datetime%] %channel%.%level_name%: %message% %context% %extra%\n",
            'Y-m-d H:i:s',
            true,
            true
        );
        $formatter->includeStacktraces(self::$isDev);

        $fileHandler = new RotatingFileHandler(
            self::$logPath . "/{$channel}.log",
            30,
            Level::Debug
        );
        $fileHandler->setFormatter($formatter);
        $logger->pushHandler($fileHandler);

        if (self::$isDev) {
            $consoleHandler = new StreamHandler('php://stderr', Level::Debug);
            $consoleHandler->setFormatter($formatter);
            $logger->pushHandler($consoleHandler);
        }

        self::$instances[$channel] = $logger;
        return $logger;
    }

    public static function requests(): MonologLogger
    {
        return self::get('requests');
    }

    public static function errors(): MonologLogger
    {
        return self::get('errors');
    }

    /**
     * @param array<mixed> $data
     * @return array<mixed>
     */
    public static function redact(array $data): array
    {
        $out = [];
        foreach ($data as $key => $value) {
            $lower = strtolower((string) $key);
            if (in_array($lower, self::REDACTED_KEYS, true)) {
                $out[$key] = '***REDACTED***';
            } elseif (is_array($value)) {
                $out[$key] = self::redact($value);
            } else {
                $out[$key] = $value;
            }
        }
        return $out;
    }
}
