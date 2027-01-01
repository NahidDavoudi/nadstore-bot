#!/usr/bin/env php
<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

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
    fwrite(STDERR, "ERROR: TELEGRAM_BOT_TOKEN is missing in .env\n");
    exit(1);
}

$store = new StateStore($root . '/' . ltrim($config->stateDbPath, '/\\'));
$bot = BotApp::create($config, $store, webhookMode: false);
$bot->run();
