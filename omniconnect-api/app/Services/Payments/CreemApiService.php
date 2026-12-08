<?php

namespace App\Services\Payments;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Minimal client for a merchant's own Creem account (no SDK). The base URL is derived from
 * the key on every call (test keys → test API), never stored.
 */
class CreemApiService
{
    public static function isTestKey(string $apiKey): bool
    {
        return str_starts_with($apiKey, CreemConstants::TEST_KEY_PREFIX);
    }

    public static function baseUrl(string $apiKey): string
    {
        return self::isTestKey($apiKey) ? CreemConstants::TEST_API_URL : CreemConstants::LIVE_API_URL;
    }

    public function request(string $apiKey, string $method, string $path, ?array $body = null, ?string $idempotencyKey = null): array
    {
        $http = Http::withHeaders(array_filter([
            'x-api-key' => $apiKey,
            'Idempotency-Key' => $idempotencyKey,
        ]))->acceptJson()->timeout(CreemConstants::HTTP_TIMEOUT)->connectTimeout(10);

        $url = self::baseUrl($apiKey).$path;
        try {
            $response = match ($method) {
                'GET' => $http->get($url),
                'DELETE' => $http->delete($url),
                default => $http->asJson()->post($url, $body ?? []),
            };
        } catch (ConnectionException $e) {
            throw new CreemApiException('Could not reach Creem: '.$e->getMessage(), 0);
        }
        if (! $response->successful()) {
            throw new CreemApiException(PaymentsUtil::providerError($response, 'Creem returned '.$response->status().'.'), $response->status());
        }

        return $response->json() ?? [];
    }

    public function createProduct(string $apiKey, array $input, ?string $idempotencyKey = null): array
    {
        return $this->request($apiKey, 'POST', '/v1/products', ['billing_type' => 'onetime'] + $input, $idempotencyKey);
    }

    /** Archiving is Creem's soft-delete: the product can no longer be bought. */
    public function archiveProduct(string $apiKey, string $productId): array
    {
        return $this->request($apiKey, 'DELETE', '/v1/products/'.rawurlencode($productId));
    }

    public function createCheckout(string $apiKey, array $input, ?string $idempotencyKey = null): array
    {
        return $this->request($apiKey, 'POST', '/v1/checkouts', $input, $idempotencyKey);
    }

    public function getCheckout(string $apiKey, string $checkoutId): array
    {
        return $this->request($apiKey, 'GET', '/v1/checkouts?checkout_id='.rawurlencode($checkoutId));
    }

    public function searchTransactions(string $apiKey, array $params): array
    {
        $query = http_build_query(array_filter(['page_size' => CreemConstants::TRANSACTION_PAGE_SIZE] + $params, fn ($v) => $v !== null));

        return $this->request($apiKey, 'GET', '/v1/transactions/search?'.$query);
    }

    /** Creem refunds a transaction in full; there is no amount to pass. */
    public function createRefund(string $apiKey, string $transactionId): array
    {
        return $this->request($apiKey, 'POST', '/v1/refunds', ['transaction_id' => $transactionId]);
    }
}
