<?php

declare(strict_types=1);

namespace NadBot\Client;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;
use NadBot\Logging\BotLogger;

final class ShopApiClient implements ShopApiClientInterface
{
    private ClientInterface $http;

    public function __construct(
        string $baseUrl,
        private readonly string $apiToken,
        ?ClientInterface $http = null,
    ) {
        $this->http = $http ?? new Client([
            'base_uri' => rtrim($baseUrl, '/') . '/',
            'timeout' => 15,
            'connect_timeout' => 8,
            'http_errors' => false,
        ]);
    }

    public function listPaidOrders(int $page = 1, int $limit = 100, ?string $paidSince = null): array
    {
        $query = [
            'status' => 'paid_group',
            'page' => max(1, $page),
            'limit' => max(1, min(100, $limit)),
        ];
        if ($paidSince !== null && trim($paidSince) !== '') {
            $query['paid_since'] = trim($paidSince);
        }

        $data = $this->request('GET', 'api/v1/admin/orders', ['query' => $query]);
        return [
            'data' => is_array($data['data'] ?? null) ? $data['data'] : [],
            'total' => (int) ($data['total'] ?? 0),
            'page' => (int) ($data['page'] ?? $page),
            'limit' => (int) ($data['limit'] ?? $limit),
            'last_page' => (int) ($data['last_page'] ?? 1),
        ];
    }

    public function getOrder(int $orderId): array
    {
        $data = $this->request('GET', "api/v1/admin/orders/{$orderId}");
        return is_array($data) ? $data : [];
    }

    public function searchProducts(string $query, int $limit = 10): array
    {
        $data = $this->request('GET', 'api/v1/products', [
            'query' => [
                'q' => trim($query),
                'limit' => max(1, min(25, $limit)),
                'include_inactive' => 'true',
            ],
        ]);
        return is_array($data['data'] ?? null) ? $data['data'] : [];
    }

    public function getProduct(int $productId): array
    {
        $data = $this->request('GET', "api/v1/products/{$productId}");
        return is_array($data) ? $data : [];
    }

    public function updateVariantStock(int $variantId, int $newQuantity, int $expectedQuantity): array
    {
        $data = $this->request('PUT', "api/v1/admin/variants/{$variantId}", [
            'json' => [
                'quantity' => $newQuantity,
                'expected_quantity' => $expectedQuantity,
            ],
        ]);
        return is_array($data) ? $data : [];
    }

    /**
     * @param array<string, mixed> $options
     */
    private function request(string $method, string $uri, array $options = []): mixed
    {
        $start = microtime(true);
        $options['headers'] = array_merge($options['headers'] ?? [], [
            'Authorization' => 'Bearer ' . $this->apiToken,
            'Accept' => 'application/json',
        ]);

        $logContext = [
            'method' => $method,
            'uri' => ltrim($uri, '/'),
        ];
        if (isset($options['query']) && is_array($options['query'])) {
            $logContext['query'] = BotLogger::redact($options['query']);
        }
        if (BotLogger::isDev() && isset($options['json']) && is_array($options['json'])) {
            $logContext['body'] = BotLogger::redact($options['json']);
        }

        try {
            $response = $this->http->request($method, ltrim($uri, '/'), $options);
        } catch (RequestException | GuzzleException $e) {
            $logContext['duration_ms'] = round((microtime(true) - $start) * 1000, 2);
            $logContext['exception'] = get_class($e);
            BotLogger::errors()->error('API transport error: ' . $e->getMessage(), $logContext);
            throw new ApiException('خطا در ارتباط با سرور فروشگاه: ' . $e->getMessage(), 0, $e);
        }

        $status = $response->getStatusCode();
        $raw = (string) $response->getBody();
        $decoded = json_decode($raw, true);
        $logContext['status'] = $status;
        $logContext['duration_ms'] = round((microtime(true) - $start) * 1000, 2);

        if ($status >= 500) {
            BotLogger::requests()->error('api_request', $logContext);
            BotLogger::errors()->error("API HTTP {$status}", $logContext + (BotLogger::isDev() ? ['response' => mb_substr($raw, 0, 1000)] : []));
        } elseif ($status >= 400) {
            BotLogger::requests()->warning('api_request', $logContext);
        } else {
            BotLogger::requests()->info('api_request', $logContext);
        }

        if ($status >= 400) {
            $msg = is_array($decoded) && isset($decoded['message'])
                ? (string) $decoded['message']
                : "خطای HTTP {$status}";
            throw new ApiException($msg, $status);
        }

        if (!is_array($decoded) || ($decoded['success'] ?? false) !== true) {
            $msg = is_array($decoded) && isset($decoded['message'])
                ? (string) $decoded['message']
                : 'پاسخ نامعتبر از سرور فروشگاه.';
            BotLogger::errors()->error($msg, $logContext + (BotLogger::isDev() ? ['response' => mb_substr($raw, 0, 1000)] : []));
            throw new ApiException($msg, $status);
        }

        return $decoded['data'] ?? null;
    }
}
