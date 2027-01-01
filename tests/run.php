#!/usr/bin/env php
<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

require_once '../vendor/autoload.php';

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use NadBot\Client\ApiException;
use NadBot\Client\ShopApiClient;
use NadBot\Client\ShopApiClientInterface;
use NadBot\Config\BotConfig;
use NadBot\Poller\PaidOrderPoller;
use NadBot\State\StateStore;

$passed = 0;
$failed = 0;
$assert = static function (bool $cond, string $label, string $detail = '') use (&$passed, &$failed): void {
    if ($cond) {
        $passed++;
        echo "[PASS] {$label}\n";
    } else {
        $failed++;
        fwrite(STDERR, "[FAIL] {$label}" . ($detail !== '' ? " — {$detail}" : '') . "\n");
    }
};

// ── 1) Auth allow-list & single-shop isolation (MySQL-backed) ───────────────
$testConfig = BotConfig::fromArray([
    'DB_HOST' => getenv('DB_HOST') ?: '127.0.0.1',
    'DB_PORT' => getenv('DB_PORT') ?: '3306',
    'DB_NAME' => getenv('DB_NAME') ?: '',
    'DB_USER' => getenv('DB_USER') ?: '',
    'DB_PASS' => getenv('DB_PASS') ?: '',
    'DB_CHARSET' => getenv('DB_CHARSET') ?: 'utf8mb4',
]);
if ($testConfig->dbName === '' || !str_contains(strtolower($testConfig->dbName), 'test')) {
    fwrite(STDERR, "ERROR: Set DB_NAME (must contain 'test'), DB_USER, DB_PASS to run MySQL tests.\n");
    exit(1);
}

$store = StateStore::fromConfig($testConfig, autoMigrate: true);
// Reset tables for deterministic test run
$ref = new ReflectionProperty(StateStore::class, 'pdo');
/** @var PDO $pdo */
$pdo = $ref->getValue($store);
$pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
foreach (['allowed_users', 'shops', 'processed_updates', 'shop_poll_state', 'notified_orders', 'pending_confirmations', 'user_sessions', 'action_confirmations'] as $tbl) {
    $pdo->exec("TRUNCATE TABLE `{$tbl}`");
}
$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

$store->upsertShop('pilot', 'پایلوت', 'https://pilot.example.com/', 'tok-pilot', true);
$store->upsertShop('second', 'دوم', 'https://second.example.com', 'tok-second', true);
$store->upsertShop('disabled_shop', 'غیرفعال', 'https://off.example.com', 'tok-off', false);
$store->setAllowedUser(7958508995, 'pilot'); // >32-bit Telegram ID verifies BIGINT UNSIGNED
$store->setAllowedUser(2002, 'second');
$store->setAllowedUser(3003, 'disabled_shop');

$missingShopRejected = false;
try {
    $store->setAllowedUser(4004, 'missing_shop');
} catch (\InvalidArgumentException) {
    $missingShopRejected = true;
}

$assert($store->resolveShopForUser(7958508995)['key'] === 'pilot', 'Allow-listed 64-bit user 7958508995 maps only to pilot');
$assert($store->resolveShopForUser(2002)['key'] === 'second', 'Allow-listed user 2002 maps only to second');
$assert($store->resolveShopForUser(9999) === null, 'Unknown Telegram user is rejected');
$assert($store->resolveShopForUser(3003) === null, 'User pointing to disabled shop is rejected');
$assert($missingShopRejected, 'Linking user to nonexistent shop is rejected');
$assert($store->ownerUserIdsForShop('pilot') === [7958508995], 'Shop pilot only notifies its own owner');
$assert($store->ownerUserIdsForShop('second') === [2002], 'Shop second only notifies its own owner');

// Rebinding user updates their single shop (never two shops)
$store->setAllowedUser(7958508995, 'second');
$assert($store->resolveShopForUser(7958508995)['key'] === 'second' && $store->ownerUserIdsForShop('pilot') === [], 'User can only be bound to one shop at a time');
$store->setAllowedUser(7958508995, 'pilot');

// ── 2) Deduplication & one-time confirmation double-tap protection ──────────
$assert($store->markUpdateProcessed(5550000001, 1000) === true, 'First 64-bit update_id accepted');
$assert($store->markUpdateProcessed(5550000001, 1001) === false, 'Duplicate 64-bit update_id rejected');

$tok = $store->createConfirmation('pilot', 7958508995, 42, 'کیف', 'مشکی', 10, 7, 300, 1000);
$assert($store->consumeConfirmation($tok, 2002, 'pilot', 1010) === null, 'Other user cannot consume confirmation token');
$assert($store->consumeConfirmation($tok, 7958508995, 'second', 1010) === null, 'Other shop cannot consume confirmation token');
$firstConsume = $store->consumeConfirmation($tok, 7958508995, 'pilot', 1010);
$assert($firstConsume !== null && (int) $firstConsume['variant_id'] === 42, 'Owner consumes valid confirmation token once');
$assert($store->consumeConfirmation($tok, 7958508995, 'pilot', 1011) === null, 'Double-tap on confirmation token is rejected');

$expiredTok = $store->createConfirmation('pilot', 7958508995, 42, 'کیف', 'مشکی', 7, 5, 60, 1000);
$assert($store->consumeConfirmation($expiredTok, 7958508995, 'pilot', 1061) === null, 'Expired confirmation token is rejected');

$actTok = $store->createActionConfirmation('pilot', 7958508995, 'order_status', ['order_id' => 12, 'status' => 'shipped'], 300, 1000);
$assert($store->consumeActionConfirmation($actTok, 2002, 'pilot', 1010) === null, 'Other user cannot consume action token');
$firstAct = $store->consumeActionConfirmation($actTok, 7958508995, 'pilot', 1010);
$assert($firstAct !== null && $firstAct['action_type'] === 'order_status', 'Owner consumes action confirmation token once');
$assert($store->consumeActionConfirmation($actTok, 7958508995, 'pilot', 1011) === null, 'Double-tap on action confirmation token is rejected');

// ── 3) PaidOrderPoller: first-run silence, >20 orders, moved statuses ───────
$fakeOrders = [];
for ($i = 1; $i <= 3; $i++) {
    $fakeOrders[] = [
        'id' => $i,
        'order_number' => "SK-OLD-{$i}",
        'status' => 'delivered',
        'total_amount' => 100000,
        'paid_at' => "2027-01-01 08:0{$i}:00",
    ];
}

$fakeClient = new class($fakeOrders) implements ShopApiClientInterface {
    /** @param array<int, array<string, mixed>> $orders */
    public function __construct(public array $orders) {}

    public function listPaidOrders(int $page = 1, int $limit = 100, ?string $paidSince = null): array
    {
        $filtered = array_values(array_filter(
            $this->orders,
            static fn(array $o): bool => $paidSince === null || strcmp((string) ($o['paid_at'] ?? ''), $paidSince) >= 0
        ));
        $total = count($filtered);
        $lastPage = max(1, (int) ceil($total / $limit));
        $slice = array_slice($filtered, ($page - 1) * $limit, $limit);
        return [
            'data' => $slice,
            'total' => $total,
            'page' => $page,
            'limit' => $limit,
            'last_page' => $lastPage,
        ];
    }

    public function listOrders(int $page = 1, int $limit = 10, ?string $status = 'paid_group', ?string $paidSince = null): array { return $this->listPaidOrders($page, $limit, $paidSince); }
    public function getOrder(int $orderId): array { return []; }
    public function updateOrderStatus(int $orderId, string $status, ?string $trackingCode = null): array { return []; }
    public function searchProducts(string $query, int $limit = 10): array { return []; }
    public function listProducts(int $page = 1, int $limit = 8, string $query = ''): array { return ['data' => [], 'total' => 0, 'page' => 1, 'limit' => $limit, 'last_page' => 1]; }
    public function getProduct(int $productId): array { return []; }
    public function toggleProductActive(int $productId): array { return []; }
    public function updateVariantStock(int $variantId, int $newQuantity, int $expectedQuantity): array { return []; }
    public function getDashboardStats(): array { return []; }
    public function getLowStockProducts(int $threshold = 5): array { return []; }
    public function getRevenue(int $days = 7): array { return []; }
    public function getTopProducts(int $limit = 5): array { return []; }
    public function getActiveDiscounts(): array { return []; }
};

$poller = new PaidOrderPoller('pilot', $fakeClient, $store);
$notified = [];
$r1 = $poller->poll(static function (array $o) use (&$notified): void {
    $notified[] = (int) $o['id'];
}, 1000);
$assert($r1['initialized_now'] === true && $r1['seen_count'] === 3 && $notified === [], 'First run marks existing orders seen without notifying');

// Add 125 new paid orders across multiple statuses (including processing/shipped)
for ($i = 4; $i <= 128; $i++) {
    $statuses = ['paid', 'processing', 'shipped'];
    $minute = str_pad((string) intdiv($i, 60), 2, '0', STR_PAD_LEFT);
    $second = str_pad((string) ($i % 60), 2, '0', STR_PAD_LEFT);
    $fakeClient->orders[] = [
        'id' => $i,
        'order_number' => "SK-NEW-{$i}",
        'status' => $statuses[$i % 3],
        'total_amount' => 250000,
        'paid_at' => "2027-01-01 09:{$minute}:{$second}",
    ];
}

$r2 = $poller->poll(static function (array $o) use (&$notified): void {
    $notified[] = (int) $o['id'];
}, 2000);
$assert($r2['initialized_now'] === false && $r2['notified_count'] === 125 && count($notified) === 125, 'Poller delivers all 125 new orders (>20, multi-page, mixed paid statuses)');

// Re-poll immediately — zero duplicates
$notifiedAgain = [];
$r3 = $poller->poll(static function (array $o) use (&$notifiedAgain): void {
    $notifiedAgain[] = (int) $o['id'];
}, 2030);
$assert($r3['notified_count'] === 0 && $notifiedAgain === [], 'Re-poll sends zero duplicate notifications');

// ── 4) ShopApiClient: Bearer token, expected_quantity, 409 conflict ─────────
$history = [];
$mock = new MockHandler([
    new Response(200, ['Content-Type' => 'application/json'], json_encode([
        'success' => true,
        'message' => 'ok',
        'data' => ['id' => 99, 'inventory' => ['quantity' => 7]],
    ])),
    new Response(409, ['Content-Type' => 'application/json'], json_encode([
        'success' => false,
        'message' => 'conflict',
    ])),
    new Response(200, ['Content-Type' => 'application/json'], json_encode([
        'success' => true,
        'message' => 'ok',
        'data' => ['data' => [], 'total' => 0, 'page' => 1, 'limit' => 100, 'last_page' => 1],
    ])),
]);
$stack = HandlerStack::create($mock);
$stack->push(Middleware::history($history));
$api = new ShopApiClient('https://pilot.example.com', 'secret-tok', new Client(['handler' => $stack, 'http_errors' => false]));

$updated = $api->updateVariantStock(99, 7, 10);
$assert((int) ($updated['inventory']['quantity'] ?? -1) === 7, 'ShopApiClient updates variant stock');
$req1 = $history[0]['request'];
$body1 = json_decode((string) $req1->getBody(), true);
$assert($req1->getHeaderLine('Authorization') === 'Bearer secret-tok', 'ShopApiClient sends Bearer service token');
$assert($body1 === ['quantity' => 7, 'expected_quantity' => 10], 'ShopApiClient sends quantity and expected_quantity');

$conflictStatus = 0;
try {
    $api->updateVariantStock(99, 5, 10);
} catch (ApiException $e) {
    $conflictStatus = $e->httpStatus;
}
$assert($conflictStatus === 409, 'ShopApiClient surfaces HTTP 409 stock conflict', "got={$conflictStatus}");

$api->listPaidOrders(1, 100, '2027-01-01 09:00:00');
$query3 = $history[2]['request']->getUri()->getQuery();
$assert(str_contains($query3, 'status=paid_group') && str_contains($query3, 'paid_since='), 'listPaidOrders sends status=paid_group and paid_since', $query3);

// ── 5) Extra owner endpoints (order status, stats, product toggle) ──────────
$extraMock = new MockHandler([
    new Response(200, ['Content-Type' => 'application/json'], json_encode(['success' => true, 'data' => ['id' => 12, 'status' => 'shipped']])),
    new Response(200, ['Content-Type' => 'application/json'], json_encode(['success' => true, 'data' => ['paid_orders_count' => 8]])),
    new Response(200, ['Content-Type' => 'application/json'], json_encode(['success' => true, 'data' => ['id' => 5, 'is_active' => 0]])),
]);
$extraHistory = [];
$extraStack = HandlerStack::create($extraMock);
$extraStack->push(Middleware::history($extraHistory));
$extraApi = new ShopApiClient('https://pilot.example.com', 'secret-tok', new Client(['handler' => $extraStack, 'http_errors' => false]));

$stRes = $extraApi->updateOrderStatus(12, 'shipped', 'TRK-99');
$stBody = json_decode((string) $extraHistory[0]['request']->getBody(), true);
$assert(($stRes['status'] ?? '') === 'shipped' && $stBody === ['status' => 'shipped', 'tracking_code' => 'TRK-99'], 'updateOrderStatus sends PATCH status + tracking_code');
$assert((int) ($extraApi->getDashboardStats()['paid_orders_count'] ?? 0) === 8, 'getDashboardStats fetches stats endpoint');
$assert((int) ($extraApi->toggleProductActive(5)['is_active'] ?? 1) === 0, 'toggleProductActive calls PATCH toggle endpoint');

echo "\nBot tests: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
