<?php

namespace App\Services\Subscriptions;

use Illuminate\Support\Facades\Http;

/**
 * Our own Creem account (platform subscriptions for customers Razorpay can't charge).
 * Port of creem-billing-api.service. Keys: services.creem.{api_key,webhook_secret}.
 */
class CreemBillingClient
{
    public const LIVE_API_URL = 'https://api.creem.io';

    public const TEST_API_URL = 'https://test-api.creem.io';

    public const TEST_KEY_PREFIX = 'creem_test_';

    public const PAID_STATUSES = ['active', 'trialing', 'paid'];

    public function isConfigured(): bool
    {
        return (bool) config('services.creem.api_key');
    }

    private function key(): string
    {
        $key = (string) config('services.creem.api_key');
        if ($key === '') {
            throw new BillingException('Creem billing is not configured', 501);
        }

        return $key;
    }

    public function request(string $method, string $path, ?array $body = null, ?string $idempotencyKey = null): array
    {
        $key = $this->key();
        $base = str_starts_with($key, self::TEST_KEY_PREFIX) ? self::TEST_API_URL : self::LIVE_API_URL;
        $headers = ['x-api-key' => $key];
        if ($idempotencyKey) {
            $headers['Idempotency-Key'] = $idempotencyKey;
        }
        $response = Http::withHeaders($headers)->acceptJson()->asJson()->timeout(20)->connectTimeout(10)
            ->send($method, $base.$path, $body === null ? [] : ['json' => $body]);
        $json = $response->json() ?? [];
        if (! $response->successful()) {
            $raw = $json['message'] ?? $json['error'] ?? null;
            $message = is_array($raw) ? implode(', ', $raw) : ($raw ?: 'Creem returned '.$response->status().'.');
            throw new BillingException($message, $response->status() >= 500 ? 502 : 400);
        }

        return is_array($json) ? $json : [];
    }

    public function createCheckout(array $input, ?string $idempotencyKey = null): array
    {
        return $this->request('POST', '/v1/checkouts', $input, $idempotencyKey);
    }

    public function getSubscription(string $id): array
    {
        return $this->request('GET', '/v1/subscriptions?subscription_id='.rawurlencode($id));
    }

    /** mode: immediate | scheduled. onExecute always 'cancel'. */
    public function cancelSubscription(string $id, string $mode): array
    {
        return $this->request('POST', '/v1/subscriptions/'.rawurlencode($id).'/cancel', ['mode' => $mode, 'onExecute' => 'cancel']);
    }

    public function upgradeSubscription(string $id, string $productId, string $updateBehavior = 'proration-none'): array
    {
        return $this->request('POST', '/v1/subscriptions/'.rawurlencode($id).'/upgrade', ['product_id' => $productId, 'update_behavior' => $updateBehavior]);
    }

    public function createCustomerPortalLink(string $customerId): array
    {
        return $this->request('POST', '/v1/customers/billing', ['customer_id' => $customerId]);
    }

    public function verifyWebhookSignature(string $rawBody, ?string $signature): bool
    {
        $secret = (string) config('services.creem.webhook_secret');
        if ($secret === '' || ! $signature) {
            return false;
        }

        return hash_equals(hash_hmac('sha256', $rawBody, $secret), strtolower($signature));
    }

    public static function isPaidStatus(?string $status): bool
    {
        return in_array(strtolower((string) $status), self::PAID_STATUSES, true);
    }
}
