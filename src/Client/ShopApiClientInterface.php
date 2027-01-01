<?php

declare(strict_types=1);

namespace NadBot\Client;

interface ShopApiClientInterface
{
    /** @return array{data: array<int, array<string, mixed>>, total: int, page: int, limit: int, last_page: int} */
    public function listPaidOrders(int $page = 1, int $limit = 100, ?string $paidSince = null): array;

    /** @return array<string, mixed> */
    public function getOrder(int $orderId): array;

    /** @return array<int, array<string, mixed>> */
    public function searchProducts(string $query, int $limit = 10): array;

    /** @return array<string, mixed> */
    public function getProduct(int $productId): array;

    /** @return array<string, mixed> */
    public function updateVariantStock(int $variantId, int $newQuantity, int $expectedQuantity): array;
}
