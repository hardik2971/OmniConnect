<?php

namespace App\Services\Payments;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Minimal Razorpay REST client bound to one merchant's own key pair (no SDK). Every call
 * throws RazorpayApiException on a non-2xx answer or a connection failure.
 */
class RazorpayClient
{
    public function __construct(private string $keyId, private string $keySecret) {}

    private function http(): PendingRequest
    {
        return Http::withBasicAuth($this->keyId, $this->keySecret)
            ->acceptJson()
            ->timeout(PaymentConstants::HTTP_TIMEOUT)
            ->connectTimeout(10)
            ->baseUrl(PaymentConstants::RAZORPAY_API_URL);
    }

    private function call(string $method, string $path, array $data = []): array
    {
        try {
            /** @var Response $response */
            $response = match ($method) {
                'GET' => $this->http()->get($path, $data),
                'PATCH' => $this->http()->asJson()->patch($path, $data),
                default => $this->http()->asJson()->post($path, (object) $data),
            };
        } catch (ConnectionException $e) {
            throw new RazorpayApiException('Could not reach Razorpay: '.$e->getMessage(), 0);
        }
        if (! $response->successful()) {
            throw new RazorpayApiException(
                PaymentsUtil::providerError($response, 'Razorpay returned '.$response->status().'.'),
                $response->status()
            );
        }

        return $response->json() ?? [];
    }

    public function listPayments(int $count = 1): array
    {
        return $this->call('GET', '/payments', ['count' => $count]);
    }

    public function fetchPayment(string $id): array
    {
        return $this->call('GET', '/payments/'.rawurlencode($id));
    }

    public function refundPayment(string $id, ?int $amountPaise = null): array
    {
        return $this->call('POST', '/payments/'.rawurlencode($id).'/refund', $amountPaise ? ['amount' => $amountPaise] : []);
    }

    public function listQrCodes(int $count = 1): array
    {
        return $this->call('GET', '/payments/qr_codes', ['count' => $count]);
    }

    public function createQrCode(array $payload): array
    {
        return $this->call('POST', '/payments/qr_codes', $payload);
    }

    public function fetchQrCode(string $id): array
    {
        return $this->call('GET', '/payments/qr_codes/'.rawurlencode($id));
    }

    public function closeQrCode(string $id): array
    {
        return $this->call('POST', '/payments/qr_codes/'.rawurlencode($id).'/close');
    }

    public function qrCodePayments(string $id, int $count = 25): array
    {
        return $this->call('GET', '/payments/qr_codes/'.rawurlencode($id).'/payments', ['count' => $count]);
    }

    public function createPaymentLink(array $payload): array
    {
        return $this->call('POST', '/payment_links', $payload);
    }

    public function fetchPaymentLink(string $id): array
    {
        return $this->call('GET', '/payment_links/'.rawurlencode($id));
    }

    public function cancelPaymentLink(string $id): array
    {
        return $this->call('POST', '/payment_links/'.rawurlencode($id).'/cancel');
    }

    public function editPaymentLink(string $id, array $payload): array
    {
        return $this->call('PATCH', '/payment_links/'.rawurlencode($id), $payload);
    }
}
