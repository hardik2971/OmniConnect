<?php

namespace App\Services\Payments;

use App\Models\RazorpayPaymentRequest;
use App\Models\RazorpayWebhookEvent;
use App\Support\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;

/**
 * Inbound webhooks from each merchant's own Razorpay account. The body is parsed to find WHICH
 * merchant sent it (our payment-request id in notes / reference_id, or the provider id), then
 * verified against that merchant's webhook secret before anything is stored or acted on.
 */
class RazorpayWebhookService
{
    public function __construct(
        private RazorpayConnectionService $connections,
        private RazorpayPaymentService $payments,
    ) {}

    public function resolveRequest(array $body): ?RazorpayPaymentRequest
    {
        $payload = $body['payload'] ?? [];
        $find = fn (?string $id) => $id ? RazorpayPaymentRequest::withoutGlobalScopes()->find($id) : null;

        foreach (['payment', 'qr_code', 'payment_link'] as $key) {
            $notes = PaymentsUtil::notesToRecord(data_get($payload, "{$key}.entity.notes"));
            if (($id = $notes[PaymentConstants::NOTE_PAYMENT_REQUEST_ID] ?? null) && ($found = $find($id))) {
                return $found;
            }
        }
        if (($ref = data_get($payload, 'payment_link.entity.reference_id')) && is_string($ref) && ($found = $find($ref))) {
            return $found;
        }
        foreach (['payment_link.entity.id', 'qr_code.entity.id'] as $path) {
            $providerId = data_get($payload, $path);
            if (is_string($providerId) && $providerId !== '') {
                $found = RazorpayPaymentRequest::withoutGlobalScopes()->where('provider_id', $providerId)->first();
                if ($found) {
                    return $found;
                }
            }
        }

        return null;
    }

    /**
     * Verify + record a delivery. Returns status invalid (bad JSON / signature), unmapped (not ours),
     * duplicate (event id already stored) or accepted (+ row).
     *
     * @return array{status: string, row?: RazorpayWebhookEvent}
     */
    public function intake(string $rawBody, ?string $signature, ?string $eventId): array
    {
        $body = json_decode($rawBody, true);
        if (! is_array($body) || empty($body['event'])) {
            return ['status' => 'invalid'];
        }
        $request = $this->resolveRequest($body);
        if (! $request) {
            return ['status' => 'unmapped'];
        }
        if (! $this->connections->verifyWebhook($request->business_id, $rawBody, $signature)) {
            return ['status' => 'invalid'];
        }

        $eventId = trim((string) $eventId) ?: hash('sha256', $rawBody);
        if (RazorpayWebhookEvent::where('event_id', $eventId)->exists()) {
            return ['status' => 'duplicate'];
        }
        try {
            $row = RazorpayWebhookEvent::create([
                'event_id' => $eventId,
                'event' => (string) $body['event'],
                'business_id' => $request->business_id,
                'status' => PaymentConstants::WEBHOOK_RECEIVED,
                'payload' => $body,
            ]);
        } catch (QueryException) {
            return ['status' => 'duplicate'];
        }

        return ['status' => 'accepted', 'row' => $row];
    }

    /** Dispatch one stored webhook row. Safe to re-run: every branch is idempotent. */
    public function process(RazorpayWebhookEvent $row): void
    {
        $body = $row->payload ?? [];
        $payload = $body['payload'] ?? [];
        $status = PaymentConstants::WEBHOOK_PROCESSED;

        try {
            $request = $this->resolveRequest($body);
            if (! $request) {
                $row->forceFill(['status' => PaymentConstants::WEBHOOK_IGNORED, 'processed_at' => now()])->save();

                return;
            }

            Tenant::run($request->business_id, function () use ($body, $payload, $request, &$status) {
                switch ($body['event'] ?? '') {
                    case 'qr_code.credited':
                    case 'payment_link.paid':
                        $entity = data_get($payload, 'payment.entity');
                        if (! is_array($entity)) {
                            $status = PaymentConstants::WEBHOOK_IGNORED;
                            break;
                        }
                        $this->payments->recordCaptured($entity, $request);
                        break;
                    case 'qr_code.closed':
                        $reason = data_get($payload, 'qr_code.entity.close_reason');
                        // `paid` closes arrive alongside qr_code.credited, which already settled it.
                        if ($reason !== 'paid') {
                            $this->payments->settleClosed(
                                $request,
                                $reason === 'on_demand' ? PaymentConstants::STATUS_CANCELLED : PaymentConstants::STATUS_EXPIRED,
                                $reason
                            );
                        }
                        break;
                    case 'payment_link.expired':
                    case 'payment_link.cancelled':
                        $expired = $body['event'] === 'payment_link.expired';
                        $this->payments->settleClosed(
                            $request,
                            $expired ? PaymentConstants::STATUS_EXPIRED : PaymentConstants::STATUS_CANCELLED,
                            $expired ? 'expired' : 'on_demand'
                        );
                        break;
                    default:
                        $status = PaymentConstants::WEBHOOK_IGNORED;
                }
            });

            $row->forceFill(['status' => $status, 'business_id' => $request->business_id, 'processed_at' => now(), 'error' => null])->save();
        } catch (\Throwable $e) {
            Log::error('[razorpay-webhook] event processing failed', ['event_id' => $row->event_id, 'error' => $e->getMessage()]);
            $row->forceFill(['status' => PaymentConstants::WEBHOOK_FAILED, 'error' => $e->getMessage()])->save();
        }
    }
}
