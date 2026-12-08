<?php

namespace App\Services\Payments;

use App\Models\RazorpayPaymentRequest;
use App\Models\RazorpayWebhookEvent;
use App\Support\Tenant;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Outbound backstop for everything a merchant's webhook would normally tell us: missed payments,
 * expiries and stuck webhook rows. Requests are grouped by business and run on its own keys;
 * a business whose keys are gone is skipped (its requests stay active until reconnect).
 */
class RazorpayReconcileService
{
    public function __construct(
        private RazorpayConnectionService $connections,
        private RazorpayPaymentService $payments,
        private RazorpayWebhookService $webhooks,
    ) {}

    private function isOverdue(RazorpayPaymentRequest $request, bool $readable): bool
    {
        if (! $request->expires_at) {
            return false;
        }
        $grace = $readable ? PaymentConstants::EXPIRY_GRACE_SECS : PaymentConstants::BLIND_EXPIRY_GRACE_SECS;

        return $request->expires_at->copy()->addSeconds($grace)->isPast();
    }

    private function expire(RazorpayPaymentRequest $request, string $reason): void
    {
        $this->payments->settleClosed($request, PaymentConstants::STATUS_EXPIRED, $reason);
    }

    private function recordQrPayments(RazorpayClient $client, RazorpayPaymentRequest $request): void
    {
        $list = $client->qrCodePayments($request->provider_id, 25);
        foreach ($list['items'] ?? [] as $entity) {
            if (($entity['status'] ?? null) === 'captured') {
                $this->payments->recordCaptured($entity, $request);
            }
        }
    }

    private function reconcileQr(RazorpayClient $client, RazorpayPaymentRequest $request): void
    {
        try {
            $live = $client->fetchQrCode($request->provider_id);
        } catch (RazorpayApiException $e) {
            Log::warning('[payment-reconcile] QR fetch failed', ['id' => $request->id, 'error' => $e->getMessage()]);
            $live = null;
        }
        if ($live && ($live['status'] ?? null) === 'closed') {
            if (($live['close_reason'] ?? null) === 'paid' || ($live['payments_count_received'] ?? 0) > 0) {
                $this->recordQrPayments($client, $request);
            }
            $request->refresh();
            if ($request->status === PaymentConstants::STATUS_ACTIVE) {
                $this->expire($request, $live['close_reason'] ?? 'closed');
            }

            return;
        }
        if ($live && ($live['payments_count_received'] ?? 0) > $request->payments_count) {
            $this->recordQrPayments($client, $request);
            $request->refresh();
        }
        if ($request->status === PaymentConstants::STATUS_ACTIVE && $this->isOverdue($request, $live !== null)) {
            if ($live) {
                try {
                    $client->closeQrCode($request->provider_id);
                } catch (RazorpayApiException $e) {
                    Log::warning('[payment-reconcile] QR close failed', ['id' => $request->id, 'error' => $e->getMessage()]);
                }
            }
            $this->expire($request, 'expired');
        }
    }

    private function reconcileLink(RazorpayClient $client, RazorpayPaymentRequest $request): void
    {
        try {
            $live = $client->fetchPaymentLink($request->provider_id);
        } catch (RazorpayApiException $e) {
            Log::warning('[payment-reconcile] link fetch failed', ['id' => $request->id, 'error' => $e->getMessage()]);
            $live = null;
        }
        $status = $live['status'] ?? null;
        if (in_array($status, ['paid', 'partially_paid'], true)) {
            foreach ($live['payments'] ?? [] as $p) {
                if (! empty($p['payment_id'])) {
                    $this->payments->recordCaptured($client->fetchPayment($p['payment_id']), $request);
                }
            }

            return;
        }
        if (in_array($status, ['expired', 'cancelled'], true)) {
            $this->expire($request, $status);

            return;
        }
        if ($this->isOverdue($request, $live !== null)) {
            if ($live) {
                try {
                    $client->cancelPaymentLink($request->provider_id);
                } catch (RazorpayApiException $e) {
                    Log::warning('[payment-reconcile] link cancel failed', ['id' => $request->id, 'error' => $e->getMessage()]);
                }
            }
            $this->expire($request, 'expired');
        }
    }

    /** Refresh the given requests against Razorpay, one client per owning business. */
    public function reconcile(iterable $requests): void
    {
        $byBusiness = [];
        foreach ($requests as $request) {
            if ($request->status === PaymentConstants::STATUS_ACTIVE && $request->provider_id) {
                $byBusiness[$request->business_id][] = $request;
            }
        }
        foreach ($byBusiness as $businessId => $list) {
            $client = $this->connections->clientFor($businessId);
            if (! $client) {
                continue;
            }
            Tenant::run($businessId, function () use ($client, $list) {
                foreach ($list as $request) {
                    try {
                        $request->kind === PaymentConstants::KIND_QR_CODE
                            ? $this->reconcileQr($client, $request)
                            : $this->reconcileLink($client, $request);
                    } catch (\Throwable $e) {
                        Log::warning('[payment-reconcile] request refresh failed', ['id' => $request->id, 'error' => $e->getMessage()]);
                    }
                }
            });
        }
    }

    /** One scheduler tick: active requests (soonest-to-expire first) + stale webhook rows. */
    public function tick(): array
    {
        $driver = RazorpayPaymentRequest::query()->getConnection()->getDriverName();
        /** @var Collection $active */
        $active = RazorpayPaymentRequest::withoutGlobalScopes()
            ->where('status', PaymentConstants::STATUS_ACTIVE)->whereNotNull('provider_id')
            ->orderByRaw($driver === 'sqlite' ? 'expires_at IS NULL' : 'ISNULL(expires_at)')
            ->orderBy('expires_at')->orderByDesc('created_at')
            ->limit(PaymentConstants::RECONCILE_BATCH)->get();
        $this->reconcile($active);

        $stale = RazorpayWebhookEvent::where('status', PaymentConstants::WEBHOOK_RECEIVED)
            ->where('created_at', '<', now()->subSeconds(PaymentConstants::WEBHOOK_STALE_AFTER_SECS))
            ->orderBy('created_at')->limit(50)->get();
        foreach ($stale as $row) {
            $this->webhooks->process($row);
        }

        return ['requests' => $active->count(), 'webhooks' => $stale->count()];
    }
}
