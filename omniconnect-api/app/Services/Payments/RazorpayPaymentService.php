<?php

namespace App\Services\Payments;

use App\Models\Order;
use App\Models\RazorpayPayment;
use App\Models\RazorpayPaymentRequest;
use App\Services\Commerce\OrderService;
use App\Support\Tenant;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Captured payments on each merchant's own Razorpay account. recordCaptured() is the single
 * choke point every capture funnels through (webhooks and the reconcile poll alike).
 */
class RazorpayPaymentService
{
    public function __construct(
        private RazorpayConnectionService $connections,
        private RazorpayPaymentRequestService $requests,
    ) {}

    private function resolveRequest(array $entity, ?RazorpayPaymentRequest $provided): ?RazorpayPaymentRequest
    {
        if ($provided) {
            return $provided;
        }
        $id = PaymentsUtil::notesToRecord($entity['notes'] ?? null)[PaymentConstants::NOTE_PAYMENT_REQUEST_ID] ?? null;

        return $id ? RazorpayPaymentRequest::withoutGlobalScopes()->find($id) : null;
    }

    /**
     * Record a captured Razorpay payment exactly once and fan out: order paid, waiting bot session,
     * outbound connector webhook and payment-received rules.
     *
     * @return array{recorded: bool, created: bool, payment: ?RazorpayPayment, reason?: string}
     */
    public function recordCaptured(array $entity, ?RazorpayPaymentRequest $request = null): array
    {
        if (empty($entity['id']) || ($entity['status'] ?? null) !== 'captured') {
            return ['recorded' => false, 'created' => false, 'payment' => null, 'reason' => 'not_captured'];
        }
        $request = $this->resolveRequest($entity, $request);
        if (! $request) {
            return ['recorded' => false, 'created' => false, 'payment' => null, 'reason' => 'unmapped'];
        }

        return Tenant::run($request->business_id, function () use ($entity, $request) {
            $businessId = $request->business_id;
            $created = false;
            $payment = RazorpayPayment::where('razorpay_payment_id', $entity['id'])->first();
            if (! $payment) {
                try {
                    $payment = new RazorpayPayment([
                        'payment_request_id' => $request->id,
                        'order_id' => $request->order_id,
                        'contact_id' => $request->contact_id,
                        'conversation_id' => $request->conversation_id,
                        'razorpay_payment_id' => $entity['id'],
                        'razorpay_order_id' => $entity['order_id'] ?? null,
                        'amount_paise' => (int) ($entity['amount'] ?? 0),
                        'currency' => strtoupper($entity['currency'] ?? $request->currency),
                        'fee_paise' => $entity['fee'] ?? null,
                        'tax_paise' => $entity['tax'] ?? null,
                        'method' => $entity['method'] ?? null,
                        'vpa' => $entity['vpa'] ?? null,
                        'payer_email' => $entity['email'] ?? null,
                        'payer_contact' => $entity['contact'] ?? null,
                        'status' => PaymentConstants::RECORD_CAPTURED,
                        'captured_at' => isset($entity['created_at']) ? Carbon::createFromTimestamp((int) $entity['created_at']) : now(),
                    ]);
                    $payment->business_id = $businessId;
                    $payment->save();
                    $created = true;
                } catch (QueryException $e) {
                    // Webhook + reconcile race: the unique index makes the loser re-read.
                    $payment = RazorpayPayment::where('razorpay_payment_id', $entity['id'])->first();
                    if (! $payment) {
                        throw $e;
                    }
                }
            }

            if ($created) {
                RazorpayPaymentRequest::whereKey($request->id)->increment('payments_count');
                RazorpayPaymentRequest::whereKey($request->id)->increment('amount_received_paise', $payment->amount_paise);
                $request->refresh();
                $request->paid_at = now();
                if ($request->usage === PaymentConstants::USAGE_SINGLE) {
                    $request->status = PaymentConstants::STATUS_PAID;
                    $request->close_reason = 'paid';
                }
                $request->save();
            }

            if ($request->order_id) {
                try {
                    $order = Order::find($request->order_id);
                    if ($order) {
                        app(OrderService::class)->markOrderPaid($order, $payment->razorpay_payment_id, 'razorpay');
                    }
                } catch (\Throwable $e) {
                    Log::error('[payment] order paid step failed', ['payment' => $payment->id, 'error' => $e->getMessage()]);
                }
            }

            if ($request->bot_session_id) {
                PaymentHooks::resumeBot('razorpay', $request->id, PaymentConstants::BRANCH_PAID);
            }

            if ($created) {
                PaymentHooks::connectorEvent($businessId, PaymentConstants::EVENT_PAYMENT_CAPTURED, [
                    'event' => PaymentConstants::EVENT_PAYMENT_CAPTURED,
                    'timestamp' => now()->toIso8601String(),
                    'data' => [
                        'provider' => 'razorpay',
                        'payment_id' => $payment->razorpay_payment_id,
                        'payment_reference' => $payment->razorpay_payment_id,
                        'payment_link_id' => $request->kind === PaymentConstants::KIND_PAYMENT_LINK ? $request->provider_id : null,
                        'amount' => PaymentsUtil::toMajor($payment->amount_paise),
                        'currency' => $payment->currency,
                        'method' => $payment->method,
                        'payment_request_id' => $request->id,
                        'kind' => $request->kind,
                        'source' => $request->source,
                        'description' => $request->description,
                        'order_id' => $request->order_id,
                        'conversation_id' => $request->conversation_id,
                        'contact_id' => $request->contact_id,
                    ],
                ]);
                if ($request->contact_id) {
                    PaymentHooks::paymentReceivedRules($businessId, $request->contact_id, $request->conversation_id, [
                        'amount' => number_format(PaymentsUtil::toMajor($payment->amount_paise), 2, '.', ''),
                        'currency' => $payment->currency,
                        'payment_id' => $payment->razorpay_payment_id,
                        'description' => (string) $request->description,
                        'payment_request_id' => $request->id,
                        'order_id' => (string) $payment->order_id,
                        'provider' => 'razorpay',
                    ]);
                }
            }

            return ['recorded' => true, 'created' => $created, 'payment' => $payment];
        });
    }

    /** A request ended without a payment: close it locally and let a waiting bot take its expired branch. */
    public function settleClosed(RazorpayPaymentRequest $request, string $status, ?string $reason): void
    {
        $this->requests->markClosed($request, $status, $reason);
        if ($request->bot_session_id) {
            PaymentHooks::resumeBot('razorpay', $request->id, PaymentConstants::BRANCH_EXPIRED);
        }
    }

    /** Close every active request for a business (disconnect / account change), at Razorpay first where possible. */
    public function closeActiveForAccount(string $businessId, string $reason): int
    {
        $active = RazorpayPaymentRequest::withoutGlobalScopes()->where('business_id', $businessId)
            ->where('status', PaymentConstants::STATUS_ACTIVE)->get();
        if ($active->isEmpty()) {
            return 0;
        }
        $client = $this->connections->clientFor($businessId);
        foreach ($active as $request) {
            try {
                if ($client && $request->provider_id) {
                    try {
                        $request->kind === PaymentConstants::KIND_QR_CODE
                            ? $client->closeQrCode($request->provider_id)
                            : $client->cancelPaymentLink($request->provider_id);
                    } catch (RazorpayApiException $e) {
                        Log::warning('[payment] could not close at Razorpay', ['id' => $request->id, 'error' => $e->getMessage()]);
                    }
                }
                $this->settleClosed($request, PaymentConstants::STATUS_CANCELLED, $reason);
            } catch (\Throwable $e) {
                Log::error('[payment] could not settle request', ['id' => $request->id, 'error' => $e->getMessage()]);
            }
        }

        return $active->count();
    }

    /** Manual close from the Payments UI. */
    public function close(string $businessId, string $id): array
    {
        $result = $this->requests->closeAtProvider($businessId, $id);
        if ($result['ok'] && $result['request']->bot_session_id) {
            PaymentHooks::resumeBot('razorpay', $result['request']->id, PaymentConstants::BRANCH_EXPIRED);
        }

        return $result;
    }

    /**
     * Refund a captured payment on the merchant's own account (full when $amountPaise is null).
     *
     * @return array{ok: bool, payment?: ?RazorpayPayment, refund_id?: ?string, error?: string}
     */
    public function refund(string $businessId, string $razorpayPaymentId, ?int $amountPaise = null): array
    {
        $client = $this->connections->clientFor($businessId);
        if (! $client) {
            return ['ok' => false, 'error' => PaymentConstants::NOT_CONNECTED_MESSAGE];
        }
        $payment = RazorpayPayment::withoutGlobalScopes()->where('business_id', $businessId)
            ->where('razorpay_payment_id', $razorpayPaymentId)->first();

        if (! $payment) {
            try {
                $refund = $client->refundPayment($razorpayPaymentId, $amountPaise && $amountPaise > 0 ? $amountPaise : null);

                return ['ok' => true, 'payment' => null, 'refund_id' => $refund['id'] ?? null];
            } catch (RazorpayApiException $e) {
                return ['ok' => false, 'error' => $e->getMessage() ?: 'Refund failed. Please try again.'];
            }
        }

        $remaining = $payment->amount_paise - $payment->refunded_amount_paise;
        if ($remaining <= 0) {
            return ['ok' => false, 'error' => 'This payment is already fully refunded.'];
        }
        $amount = $amountPaise && $amountPaise > 0 ? min($amountPaise, $remaining) : $remaining;
        try {
            $refund = $client->refundPayment($razorpayPaymentId, $amount);
        } catch (RazorpayApiException $e) {
            return ['ok' => false, 'error' => $e->getMessage() ?: 'Refund failed. Please try again.'];
        }
        RazorpayPayment::withoutGlobalScopes()->whereKey($payment->id)->increment('refunded_amount_paise', $amount);
        $payment->refresh();
        $payment->forceFill([
            'refund_id' => $refund['id'] ?? null,
            'refunded_at' => now(),
            'status' => $payment->refunded_amount_paise >= $payment->amount_paise ? PaymentConstants::RECORD_REFUNDED : PaymentConstants::RECORD_PARTIALLY_REFUNDED,
        ])->save();

        return ['ok' => true, 'payment' => $payment, 'refund_id' => $refund['id'] ?? null];
    }

    public function paginate(string $businessId, array $q, int $perPage): LengthAwarePaginator
    {
        $query = RazorpayPayment::withoutGlobalScopes()->where('payments.business_id', $businessId)
            ->with([
                'paymentRequest' => fn ($r) => $r->withoutGlobalScopes()->select('id', 'kind', 'name', 'description', 'source', 'short_url', 'image_url'),
                'contact' => fn ($c) => $c->withoutGlobalScopes()->select('id', 'name', 'country_code', 'phone', 'wa_id'),
                'order' => fn ($o) => $o->withoutGlobalScopes()->select('id', 'payment_status', 'status'),
            ]);
        if (! empty($q['status'])) {
            $query->where('status', $q['status']);
        }
        if (! empty($q['kind'])) {
            $query->whereHas('paymentRequest', fn ($r) => $r->withoutGlobalScopes()->where('kind', $q['kind']));
        }
        if (! empty($q['from'])) {
            $query->where('created_at', '>=', Carbon::parse($q['from'])->startOfDay());
        }
        if (! empty($q['to'])) {
            $query->where('created_at', '<=', Carbon::parse($q['to'])->endOfDay());
        }
        if (($search = trim((string) ($q['search'] ?? ''))) !== '') {
            $query->where(function ($w) use ($search) {
                $like = "%{$search}%";
                $w->where('razorpay_payment_id', 'like', $like)->orWhere('vpa', 'like', $like)
                    ->orWhere('payer_contact', 'like', $like)->orWhere('payer_email', 'like', $like)
                    ->orWhereHas('paymentRequest', fn ($r) => $r->withoutGlobalScopes()->where('description', 'like', $like))
                    ->orWhereHas('contact', fn ($c) => $c->withoutGlobalScopes()->where('name', 'like', $like));
            });
        }

        return $query->orderByDesc('created_at')->paginate($perPage);
    }

    public function summary(string $businessId): array
    {
        $scope = fn () => RazorpayPayment::withoutGlobalScopes()->where('business_id', $businessId);
        $requests = fn () => RazorpayPaymentRequest::withoutGlobalScopes()->where('business_id', $businessId)->where('status', PaymentConstants::STATUS_ACTIVE);
        $since30 = now()->subDays(30);

        return [
            'collected_today_paise' => (int) $scope()->where('created_at', '>=', now()->startOfDay())->sum('amount_paise'),
            'collected_30d_paise' => (int) $scope()->where('created_at', '>=', $since30)->sum('amount_paise'),
            'payments_30d' => $scope()->where('created_at', '>=', $since30)->count(),
            'active_qr_codes' => $requests()->where('kind', PaymentConstants::KIND_QR_CODE)->count(),
            'active_links' => $requests()->where('kind', PaymentConstants::KIND_PAYMENT_LINK)->count(),
        ];
    }
}
