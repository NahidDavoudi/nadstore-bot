<?php

declare(strict_types=1);

namespace NadBot\Client;

interface ShopApiClientInterface
{
    /** @return array{data: array<int, array<string, mixed>>, total: int, page: int, limit: int, last_page: int} */
    public function listPaidOrders(int $page = 1, int $limit = 100, ?string $paidSince = null): array;

    /** @return array{data: array<int, array<string, mixed>>, total: int, page: int, limit: int, last_page: int} */
    public function listOrders(int $page = 1, int $limit = 10, ?string $status = 'paid_group', ?string $paidSince = null): array;

    /** @return array<string, mixed> */
    public function getOrder(int $orderId): array;

    /** @return array<string, mixed> */
    public function updateOrderStatus(int $orderId, string $status, ?string $trackingCode = null): array;

    /** @return array<int, array<string, mixed>> */
    public function searchProducts(string $query, int $limit = 10): array;

    /** @return array{data: array<int, array<string, mixed>>, total: int, page: int, limit: int, last_page: int} */
    public function listProducts(int $page = 1, int $limit = 8, string $query = ''): array;

    /** @return array<string, mixed> */
    public function getProduct(int $productId): array;

    /** @return array<string, mixed> */
    public function toggleProductActive(int $productId): array;

    /** @return array<string, mixed> */
    public function updateVariantStock(int $variantId, int $newQuantity, int $expectedQuantity): array;

    /** @return array<string, mixed> */
    public function getDashboardStats(): array;

    /** @return array<int, array<string, mixed>> */
    public function getLowStockProducts(int $threshold = 5): array;

    /** @return array<int, array<string, mixed>> */
    public function getRevenue(int $days = 7): array;

    /** @return array<int, array<string, mixed>> */
    public function getTopProducts(int $limit = 5): array;

    /** @return array<int, array<string, mixed>> */
    public function getActiveDiscounts(): array;
}
