<?php

namespace App\Services\Payments;

use App\Models\CreemPayment;
use App\Models\CreemPaymentRequest;
use App\Models\CreemWebhookEvent;
use App\Support\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;

/**
 * Inbound webhooks from each merchant's own Creem account: map the body to one of our requests
 * (metadata / request_id / checkout id / multiple-use product id) to find the merchant, verify
 * `creem-signature` with that merchant's secret, dedupe on the event id, then process.
 */
class CreemWebhookService
{
    public function __construct(
        private CreemConnectionService $connections,
        private CreemPaymentService $payments,
    ) {}

    public function resolveRequest(array $body): ?CreemPaymentRequest
    {
        $object = $body['object'] ?? null;
        if (! is_array($object)) {
            return null;
        }
        $requestId = PaymentsUtil::notesToRecord($object['metadata'] ?? null)[CreemConstants::META_PAYMENT_REQUEST_ID]
            ?? ($object['request_id'] ?? null);
        if ($requestId && ($found = CreemPaymentRequest::withoutGlobalScopes()->find($requestId))) {
            return $found;
        }
        if (! empty($object['id']) && ($found = CreemPaymentRequest::withoutGlobalScopes()->where('provider_checkout_id', $object['id'])->first())) {
            return $found;
        }
        $productId = is_string($object['product'] ?? null) ? $object['product'] : ($object['product']['id'] ?? null);
        if ($productId) {
            // Single-use requests share a container product, so only a multiple-use product maps safely.
            return CreemPaymentRequest::withoutGlobalScopes()->where('provider_product_id', $productId)
                ->where('usage', PaymentConstants::USAGE_MULTIPLE)->first();
        }

        return null;
    }

    public function intake(string $rawBody, ?string $signature): array
    {
        $body = json_decode($rawBody, true);
        if (! is_array($body) || empty($body['eventType'])) {
            return ['status' => 'invalid'];
        }
        $request = $this->resolveRequest($body);
        if (! $request) {
            return ['status' => 'unmapped'];
        }
        if (! $this->connections->verifyWebhook($request->business_id, $rawBody, $signature)) {
            return ['status' => 'invalid'];
        }
        $eventId = trim((string) ($body['id'] ?? '')) ?: hash('sha256', $rawBody);
        if (CreemWebhookEvent::where('event_id', $eventId)->exists()) {
            return ['status' => 'duplicate'];
        }
        try {
            $row = CreemWebhookEvent::create([
                'event_id' => $eventId,
                'event' => (string) $body['eventType'],
                'business_id' => $request->business_id,
                'status' => PaymentConstants::WEBHOOK_RECEIVED,
                'payload' => $body,
            ]);
        } catch (QueryException) {
            return ['status' => 'duplicate'];
        }

        return ['status' => 'accepted', 'row' => $row];
    }

    private static function transactionId(mixed $object): ?string
    {
        $t = is_array($object) ? ($object['transaction'] ?? null) : null;

        return is_string($t) ? $t : (is_array($t) ? ($t['id'] ?? null) : null);
    }

    public function process(CreemWebhookEvent $row): void
    {
        $body = $row->payload ?? [];
        $status = PaymentConstants::WEBHOOK_PROCESSED;
        try {
            $request = $this->resolveRequest($body);
            if (! $request) {
                $row->forceFill(['status' => PaymentConstants::WEBHOOK_IGNORED, 'processed_at' => now()])->save();

                return;
            }
            Tenant::run($request->business_id, function () use ($body, $request, &$status) {
                $object = $body['object'] ?? [];
                switch ($body['eventType'] ?? '') {
                    case 'checkout.completed':
                        $transaction = CreemPaymentService::transactionFromCheckout($object, $request);
                        if (! $transaction) {
                            $status = PaymentConstants::WEBHOOK_IGNORED;
                            break;
                        }
                        $this->payments->recordCaptured($transaction, $request, $object['id'] ?? null);
                        break;
                    case 'refund.created':
                        $txn = self::transactionId($object);
                        $payment = $txn ? CreemPayment::where('creem_transaction_id', $txn)->first() : null;
                        if ($payment && $payment->status !== PaymentConstants::RECORD_REFUNDED) {
                            $payment->forceFill([
                                'status' => PaymentConstants::RECORD_REFUNDED,
                                'refunded_amount_cents' => $payment->amount_cents,
                                'refunded_at' => now(),
                            ])->save();
                        }
                        break;
                    case 'dispute.created':
                        $txn = self::transactionId($object);
                        $payment = $txn ? CreemPayment::where('creem_transaction_id', $txn)->first() : null;
                        if ($payment && ! in_array($payment->status, [PaymentConstants::RECORD_REFUNDED, PaymentConstants::RECORD_DISPUTED], true)) {
                            $payment->forceFill(['status' => PaymentConstants::RECORD_DISPUTED])->save();
                        }
                        Log::error('[creem-webhook] dispute opened', ['request' => $request->id, 'business' => $request->business_id]);
                        break;
                    default:
                        $status = PaymentConstants::WEBHOOK_IGNORED;
                }
            });
            $row->forceFill(['status' => $status, 'business_id' => $request->business_id, 'processed_at' => now(), 'error' => null])->save();
        } catch (\Throwable $e) {
            Log::error('[creem-webhook] event processing failed', ['event_id' => $row->event_id, 'error' => $e->getMessage()]);
            $row->forceFill(['status' => PaymentConstants::WEBHOOK_FAILED, 'error' => $e->getMessage()])->save();
        }
    }
}
