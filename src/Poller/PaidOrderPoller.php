<?php

declare(strict_types=1);

namespace NadBot\Poller;

use NadBot\Client\ShopApiClientInterface;
use NadBot\State\StateStore;

final class PaidOrderPoller
{
    private const PAGE_LIMIT = 100;
    private const OVERLAP_SECONDS = 600; // 10 minutes overlap to avoid clock skew / late commits

    public function __construct(
        private readonly string $shopKey,
        private readonly ShopApiClientInterface $api,
        private readonly StateStore $store,
    ) {}

    /**
     * Poll one shop for new paid orders (covering paid, processing, shipped, delivered).
     *
     * - First run: marks all existing paid orders as seen WITHOUT notifying.
     * - Subsequent runs: paginates ALL pages using `paid_since` overlap and deduplicates
     *   against `notified_orders`, so >20 orders or status transitions never get missed.
     *
     * @param callable(array<string, mixed>): void $onNewOrder
     * @return array{initialized_now: bool, seen_count: int, notified_count: int, last_paid_at: ?string}
     */
    public function poll(callable $onNewOrder, ?int $now = null): array
    {
        $ts = $now ?? time();
        $state = $this->store->getPollState($this->shopKey);
        $isFirstRun = $state['initialized'] === 0;

        $paidSince = null;
        if (!$isFirstRun && $state['last_paid_at'] !== null) {
            $cursorTs = strtotime($state['last_paid_at']);
            if ($cursorTs !== false) {
                $paidSince = date('Y-m-d H:i:s', max(0, $cursorTs - self::OVERLAP_SECONDS));
            }
        }

        $orders = $this->fetchAllPaidOrders($paidSince);
        $newestPaidAt = $state['last_paid_at'];

        // Sort oldest-first so notifications arrive chronologically
        usort($orders, static function (array $a, array $b): int {
            $ta = (string) ($a['paid_at'] ?? $a['created_at'] ?? '');
            $tb = (string) ($b['paid_at'] ?? $b['created_at'] ?? '');
            if ($ta !== $tb) {
                return strcmp($ta, $tb);
            }
            return ((int) ($a['id'] ?? 0)) <=> ((int) ($b['id'] ?? 0));
        });

        $seenCount = 0;
        $notifiedCount = 0;

        foreach ($orders as $order) {
            $orderId = (int) ($order['id'] ?? 0);
            if ($orderId <= 0) {
                continue;
            }

            $paidAt = trim((string) ($order['paid_at'] ?? $order['created_at'] ?? ''));
            if ($paidAt !== '' && ($newestPaidAt === null || strcmp($paidAt, $newestPaidAt) > 0)) {
                $newestPaidAt = $paidAt;
            }

            $orderNumber = (string) ($order['order_number'] ?? "#{$orderId}");
            $status = (string) ($order['status'] ?? 'paid');

            if ($isFirstRun) {
                $this->store->markOrderNotified($this->shopKey, $orderId, $orderNumber, $status, $ts);
                $seenCount++;
                continue;
            }

            if ($this->store->isOrderNotified($this->shopKey, $orderId)) {
                continue;
            }

            // Deliver notification first; mark notified only if delivery callback succeeds
            $onNewOrder($order);
            $this->store->markOrderNotified($this->shopKey, $orderId, $orderNumber, $status, $ts);
            $notifiedCount++;
        }

        $this->store->savePollState($this->shopKey, true, $newestPaidAt, $ts);

        return [
            'initialized_now' => $isFirstRun,
            'seen_count' => $seenCount,
            'notified_count' => $notifiedCount,
            'last_paid_at' => $newestPaidAt,
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function fetchAllPaidOrders(?string $paidSince): array
    {
        $all = [];
        $page = 1;
        $maxPages = 50; // defensive ceiling (up to 5,000 orders per poll)

        do {
            $res = $this->api->listPaidOrders($page, self::PAGE_LIMIT, $paidSince);
            $items = $res['data'];
            foreach ($items as $row) {
                $all[] = $row;
            }
            $lastPage = max(1, (int) $res['last_page']);
            $page++;
        } while ($page <= $lastPage && $page <= $maxPages && count($items) > 0);

        return $all;
    }
}
