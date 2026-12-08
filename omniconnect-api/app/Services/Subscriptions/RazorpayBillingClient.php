<?php

namespace App\Services\Subscriptions;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

/**
 * Our own Razorpay account (platform subscriptions) — port of config/razorpay.ts usage.
 * Keys: services.razorpay.{key_id,key_secret,webhook_secret}.
 */
class RazorpayBillingClient
{
    public const BASE_URL = 'https://api.razorpay.com/v1';

    public function isConfigured(): bool
    {
        return (bool) config('services.razorpay.key_id') && (bool) config('services.razorpay.key_secret');
    }

    public function keyId(): ?string
    {
        return config('services.razorpay.key_id');
    }

    private function http(): PendingRequest
    {
        if (! $this->isConfigured()) {
            throw new BillingException('Razorpay is not configured', 501);
        }

        return Http::withBasicAuth((string) config('services.razorpay.key_id'), (string) config('services.razorpay.key_secret'))
            ->acceptJson()->asJson()->timeout(20)->connectTimeout(10);
    }

    private function call(string $method, string $path, array $payload = []): array
    {
        $response = $this->http()->send($method, self::BASE_URL.$path, $method === 'GET' ? [] : ['json' => $payload]);
        $json = $response->json() ?? [];
        if (! $response->successful()) {
            $description = $json['error']['description'] ?? ('Razorpay returned '.$response->status().'.');
            throw new BillingException($description, $response->status() >= 500 ? 502 : 400);
        }

        return $json;
    }

    public function createSubscription(array $payload): array
    {
        return $this->call('POST', '/subscriptions', $payload);
    }

    public function fetchSubscription(string $id): array
    {
        return $this->call('GET', '/subscriptions/'.rawurlencode($id));
    }

    public function cancelSubscription(string $id, bool $atCycleEnd): array
    {
        return $this->call('POST', '/subscriptions/'.rawurlencode($id).'/cancel', ['cancel_at_cycle_end' => $atCycleEnd ? 1 : 0]);
    }

    public function fetchPayment(string $id): array
    {
        return $this->call('GET', '/payments/'.rawurlencode($id));
    }

    public function fetchCardDetails(string $paymentId): array
    {
        return $this->call('GET', '/payments/'.rawurlencode($paymentId).'/card');
    }

    public function fetchInvoice(string $id): array
    {
        return $this->call('GET', '/invoices/'.rawurlencode($id));
    }

    /** HMAC-SHA256 of the raw webhook body with services.razorpay.webhook_secret. */
    public function verifyWebhookSignature(string $rawBody, ?string $signature): bool
    {
        $secret = (string) config('services.razorpay.webhook_secret');
        if ($secret === '' || ! $signature) {
            return false;
        }

        return hash_equals(hash_hmac('sha256', $rawBody, $secret), $signature);
    }

    /** Checkout signature: HMAC-SHA256(`a|b`, key_secret). */
    public function verifyCheckoutSignature(string $first, string $second, string $signature): bool
    {
        $secret = (string) config('services.razorpay.key_secret');
        if ($secret === '') {
            return false;
        }

        return hash_equals(hash_hmac('sha256', $first.'|'.$second, $secret), $signature);
    }
}
