<?php
ini_set('log_errors', '1');
ini_set('error_log', __DIR__ . '/../storage/php-error.log');
error_reporting(E_ALL);
declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/vendor/autoload.php';

use Dotenv\Dotenv;
use NadBot\Bot\BotApp;
use NadBot\Config\BotConfig;
use NadBot\Logging\BotLogger;
use NadBot\State\StateStore;

Dotenv::createImmutable($root)->safeLoad();
BotLogger::boot($root . '/storage/logs');
$config = BotConfig::fromArray(array_merge(getenv(), $_ENV));

if ($config->botToken === '') {
    BotLogger::errors()->error('Webhook rejected: TELEGRAM_BOT_TOKEN not configured');
    http_response_code(500);
    exit('Bot token not configured.');
}

// Reject webhook requests missing or failing the secret token header
if ($config->webhookSecret !== '') {
    $received = (string) ($_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] ?? '');
    if (!hash_equals($config->webhookSecret, $received)) {
        BotLogger::requests()->warning('webhook_forbidden', [
            'ip' => $_SERVER['REMOTE_ADDR'] ?? null,
        ]);
        http_response_code(403);
        exit('Forbidden.');
    }
}

$store = new StateStore($root . '/' . ltrim($config->stateDbPath, '/\\'));
$bot = BotApp::create($config, $store, webhookMode: true);
$bot->run();
