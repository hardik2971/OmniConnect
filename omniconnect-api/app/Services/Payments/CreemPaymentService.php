<?php

namespace App\Services\Payments;

use App\Models\CreemPayment;
use App\Models\CreemPaymentRequest;
use App\Models\Order;
use App\Services\Commerce\OrderService;
use App\Support\Tenant;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Captured payments on each merchant's own Creem account. recordCaptured() is the single choke
 * point (webhook, signed return redirect and reconcile poll). Not gated on the request still being
 * active: a locally closed single-use checkout stays payable at Creem and that money is real.
 */
class CreemPaymentService
{
    public function __construct(
        private CreemConnectionService $connections,
        private CreemPaymentRequestService $requests,
        private CreemApiService $api,
    ) {}

    private static function idOf(mixed $value): ?string
    {
        if (! $value) {
            return null;
        }

        return is_string($value) ? $value : ($value['id'] ?? null);
    }

    private function resolveRequest(array $transaction, ?CreemPaymentRequest $provided, ?string $checkoutId): ?CreemPaymentRequest
    {
        if ($provided) {
            return $provided;
        }
        $id = PaymentsUtil::notesToRecord($transaction['metadata'] ?? null)[CreemConstants::META_PAYMENT_REQUEST_ID] ?? null;
        if ($id && ($found = CreemPaymentRequest::withoutGlobalScopes()->find($id))) {
            return $found;
        }

        return $checkoutId ? CreemPaymentRequest::withoutGlobalScopes()->where('provider_checkout_id', $checkoutId)->first() : null;
    }

    /** Build the transaction shape from a checkout's embedded order. */
    public static function transactionFromCheckout(array $checkout, CreemPaymentRequest $request): ?array
    {
        $order = is_array($checkout['order'] ?? null) ? $checkout['order'] : null;
        if (! $order || empty($order['transaction'])) {
            return null;
        }

        return [
            'id' => $order['transaction'],
            'amount' => $order['amount'] ?? 0,
            'amount_paid' => $order['amount_paid'] ?? null,
            'tax_amount' => $order['tax_amount'] ?? null,
            'discount_amount' => $order['discount_amount'] ?? null,
            'currency' => $order['currency'] ?? $request->currency,
            'status' => 'paid',
            'order' => $order,
            'customer' => $checkout['customer'] ?? null,
            'created_at' => $order['created_at'] ?? null,
        ];
    }

    public function recordCaptured(array $transaction, ?CreemPaymentRequest $request = null, ?string $checkoutId = null): array
    {
        if (empty($transaction['id']) || ($transaction['status'] ?? null) !== 'paid') {
            return ['recorded' => false, 'created' => false, 'payment' => null, 'reason' => 'not_paid'];
        }
        $request = $this->resolveRequest($transaction, $request, $checkoutId);
        if (! $request) {
            return ['recorded' => false, 'created' => false, 'payment' => null, 'reason' => 'unmapped'];
        }

        return Tenant::run($request->business_id, function () use ($transaction, $request, $checkoutId) {
            $businessId = $request->business_id;
            $customer = is_array($transaction['customer'] ?? null) ? $transaction['customer'] : null;
            $created = false;
            $payment = CreemPayment::where('creem_transaction_id', $transaction['id'])->first();
            if (! $payment) {
                try {
                    $payment = new CreemPayment([
                        'creem_payment_request_id' => $request->id,
                        'order_id' => $request->order_id,
                        'contact_id' => $request->contact_id,
                        'conversation_id' => $request->conversation_id,
                        'creem_transaction_id' => $transaction['id'],
                        'creem_order_id' => self::idOf($transaction['order'] ?? null),
                        'creem_checkout_id' => $checkoutId ?? $request->provider_checkout_id,
                        'creem_customer_id' => self::idOf($transaction['customer'] ?? null),
                        'amount_cents' => (int) ($transaction['amount'] ?? 0),
                        'amount_paid_cents' => $transaction['amount_paid'] ?? null,
                        'tax_cents' => $transaction['tax_amount'] ?? null,
                        'discount_cents' => $transaction['discount_amount'] ?? null,
                        'currency' => strtoupper($transaction['currency'] ?? $request->currency),
                        'tax_country' => $transaction['tax_country'] ?? null,
                        'payer_email' => $customer['email'] ?? null,
                        'payer_name' => $customer['name'] ?? null,
                        'status' => PaymentConstants::RECORD_CAPTURED,
                        'captured_at' => ! empty($transaction['created_at']) ? Carbon::parse($transaction['created_at']) : now(),
                    ]);
                    $payment->business_id = $businessId;
                    $payment->save();
                    $created = true;
                } catch (QueryException $e) {
                    $payment = CreemPayment::where('creem_transaction_id', $transaction['id'])->first();
                    if (! $payment) {
                        throw $e;
                    }
                }
            }

            if ($created) {
                CreemPaymentRequest::whereKey($request->id)->increment('payments_count');
                CreemPaymentRequest::whereKey($request->id)->increment('amount_received_cents', $payment->amount_cents);
                $wasActive = $request->status === PaymentConstants::STATUS_ACTIVE;
                $request->refresh();
                $request->paid_at = now();
                if ($request->usage === PaymentConstants::USAGE_SINGLE) {
                    $request->status = PaymentConstants::STATUS_PAID;
                    $request->close_reason = 'paid';
                }
                $request->save();
                if (! $wasActive) {
                    Log::warning('[creem-payment] payment arrived after the request was closed', ['request' => $request->id]);
                }
            }

            if ($request->order_id) {
                try {
                    $order = Order::find($request->order_id);
                    if ($order) {
                        app(OrderService::class)->markOrderPaid($order, $payment->creem_transaction_id, 'creem');
                    }
                } catch (\Throwable $e) {
                    Log::error('[creem-payment] order paid step failed', ['payment' => $payment->id, 'error' => $e->getMessage()]);
                }
            }
            if ($request->bot_session_id) {
                PaymentHooks::resumeBot('creem', $request->id, PaymentConstants::BRANCH_PAID);
            }
            if ($created) {
                PaymentHooks::connectorEvent($businessId, PaymentConstants::EVENT_PAYMENT_CAPTURED, [
                    'event' => PaymentConstants::EVENT_PAYMENT_CAPTURED,
                    'timestamp' => now()->toIso8601String(),
                    'data' => [
                        'provider' => 'creem',
                        'payment_id' => $payment->creem_transaction_id,
                        'payment_reference' => $payment->creem_transaction_id,
                        'payment_link_id' => $request->provider_checkout_id ?? $request->provider_product_id,
                        'amount' => PaymentsUtil::toMajor($payment->amount_cents),
                        'currency' => $payment->currency,
                        'method' => 'creem',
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
                        'amount' => number_format(PaymentsUtil::toMajor($payment->amount_cents), 2, '.', ''),
                        'currency' => $payment->currency,
                        'payment_id' => $payment->creem_transaction_id,
                        'description' => (string) $request->description,
                        'payment_request_id' => $request->id,
                        'order_id' => (string) $payment->order_id,
                        'provider' => 'creem',
                    ]);
                }
            }

            return ['recorded' => true, 'created' => $created, 'payment' => $payment];
        });
    }

    public function settleClosed(CreemPaymentRequest $request, string $status, ?string $reason): void
    {
        $this->requests->markClosed($request, $status, $reason);
        if ($request->bot_session_id) {
            PaymentHooks::resumeBot('creem', $request->id, PaymentConstants::BRANCH_EXPIRED);
        }
    }

    public function closeActiveForAccount(string $businessId, string $reason): int
    {
        $active = CreemPaymentRequest::withoutGlobalScopes()->where('business_id', $businessId)
            ->where('status', PaymentConstants::STATUS_ACTIVE)->get();
        foreach ($active as $request) {
            try {
                $closed = $this->requests->closeAtProvider($businessId, $request);
                if (! $closed['ok']) {
                    Log::warning('[creem-payment] could not close at Creem', ['id' => $request->id, 'error' => $closed['error']]);
                }
                $this->settleClosed($request, PaymentConstants::STATUS_CANCELLED, $reason);
            } catch (\Throwable $e) {
                Log::error('[creem-payment] could not settle request', ['id' => $request->id, 'error' => $e->getMessage()]);
            }
        }

        return $active->count();
    }

    public function close(string $businessId, string $id): array
    {
        $request = CreemPaymentRequest::withoutGlobalScopes()->where('business_id', $businessId)->find($id);
        if (! $request) {
            return ['ok' => false, 'error' => 'Payment request not found.', 'status' => 404];
        }
        if ($request->status !== PaymentConstants::STATUS_ACTIVE) {
            return ['ok' => false, 'error' => 'This payment request is already closed.'];
        }
        $closed = $this->requests->closeAtProvider($businessId, $request);
        if (! $closed['ok']) {
            return $closed;
        }
        $this->settleClosed($request, PaymentConstants::STATUS_CANCELLED, 'on_demand');

        return ['ok' => true, 'request' => $request];
    }

    /** Creem refunds a transaction in full only. */
    public function refund(string $businessId, string $transactionId): array
    {
        $apiKey = $this->connections->apiKeyFor($businessId);
        if (! $apiKey) {
            return ['ok' => false, 'error' => CreemConstants::NOT_CONNECTED_MESSAGE];
        }
        $payment = CreemPayment::withoutGlobalScopes()->where('business_id', $businessId)->where('creem_transaction_id', $transactionId)->first();
        if ($payment && $payment->refunded_amount_cents >= $payment->amount_cents) {
            return ['ok' => false, 'error' => 'This payment is already refunded.'];
        }
        try {
            $refund = $this->api->createRefund($apiKey, $transactionId);
        } catch (CreemApiException $e) {
            return ['ok' => false, 'error' => $e->getMessage() ?: 'Refund failed. Please try again.'];
        }
        if ($payment) {
            $payment->forceFill([
                'refund_id' => $refund['id'] ?? null,
                'refunded_at' => now(),
                'refunded_amount_cents' => $payment->amount_cents,
                'status' => PaymentConstants::RECORD_REFUNDED,
            ])->save();
        }

        return ['ok' => true, 'payment' => $payment, 'refund_id' => $refund['id'] ?? null];
    }

    public function paginate(string $businessId, array $q, int $perPage): LengthAwarePaginator
    {
        $query = CreemPayment::withoutGlobalScopes()->where('creem_payments.business_id', $businessId)->with([
            'creemPaymentRequest' => fn ($r) => $r->withoutGlobalScopes()->select('id', 'kind', 'name', 'description', 'source', 'checkout_url', 'image_url'),
            'contact' => fn ($c) => $c->withoutGlobalScopes()->select('id', 'name', 'country_code', 'phone', 'wa_id'),
            'order' => fn ($o) => $o->withoutGlobalScopes()->select('id', 'payment_status', 'status'),
        ]);
        if (! empty($q['status'])) {
            $query->where('status', $q['status']);
        }
        if (! empty($q['kind'])) {
            $query->whereHas('creemPaymentRequest', fn ($r) => $r->withoutGlobalScopes()->where('kind', $q['kind']));
        }
        if (! empty($q['from'])) {
            $query->where('created_at', '>=', Carbon::parse($q['from'])->startOfDay());
        }
        if (! empty($q['to'])) {
            $query->where('created_at', '<=', Carbon::parse($q['to'])->endOfDay());
        }
        if (($search = trim((string) ($q['search'] ?? ''))) !== '') {
            $like = "%{$search}%";
            $query->where(fn ($w) => $w->where('creem_transaction_id', 'like', $like)->orWhere('payer_email', 'like', $like)
                ->orWhere('payer_name', 'like', $like)
                ->orWhereHas('creemPaymentRequest', fn ($r) => $r->withoutGlobalScopes()->where('description', 'like', $like))
                ->orWhereHas('contact', fn ($c) => $c->withoutGlobalScopes()->where('name', 'like', $like)));
        }

        return $query->orderByDesc('created_at')->paginate($perPage);
    }

    public function summary(string $businessId): array
    {
        $scope = fn () => CreemPayment::withoutGlobalScopes()->where('business_id', $businessId);
        $active = fn () => CreemPaymentRequest::withoutGlobalScopes()->where('business_id', $businessId)->where('status', PaymentConstants::STATUS_ACTIVE);
        $since30 = now()->subDays(30);

        return [
            'currency' => $this->connections->find($businessId)?->currency,
            'collected_today_cents' => (int) $scope()->where('created_at', '>=', now()->startOfDay())->sum('amount_cents'),
            'collected_30d_cents' => (int) $scope()->where('created_at', '>=', $since30)->sum('amount_cents'),
            'payments_30d' => $scope()->where('created_at', '>=', $since30)->count(),
            'active_qr_codes' => $active()->where('kind', PaymentConstants::KIND_QR_CODE)->count(),
            'active_links' => $active()->where('kind', PaymentConstants::KIND_PAYMENT_LINK)->count(),
        ];
    }
}
