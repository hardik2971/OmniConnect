<?php

namespace App\Services\Payments;

use App\Models\CreemPaymentRequest;
use App\Models\CreemWebhookEvent;
use App\Support\Tenant;
use Illuminate\Support\Facades\Log;

/** Outbound backstop for Creem: missed payments, expiries (Creem sets none) and stuck webhook rows. */
class CreemReconcileService
{
    public function __construct(
        private CreemConnectionService $connections,
        private CreemApiService $api,
        private CreemPaymentService $payments,
        private CreemWebhookService $webhooks,
    ) {}

    private function isOverdue(CreemPaymentRequest $request, bool $readable): bool
    {
        if (! $request->expires_at) {
            return false;
        }
        $grace = $readable ? CreemConstants::EXPIRY_GRACE_SECS : CreemConstants::BLIND_EXPIRY_GRACE_SECS;

        return $request->expires_at->copy()->addSeconds($grace)->isPast();
    }

    private function reconcileCheckout(string $apiKey, CreemPaymentRequest $request): void
    {
        try {
            $live = $this->api->getCheckout($apiKey, $request->provider_checkout_id);
        } catch (CreemApiException $e) {
            Log::warning('[creem-reconcile] checkout fetch failed', ['id' => $request->id, 'error' => $e->getMessage()]);
            $live = null;
        }
        if ($live && ($live['status'] ?? null) === 'completed' && ($txn = CreemPaymentService::transactionFromCheckout($live, $request))) {
            $this->payments->recordCaptured($txn, $request, $live['id'] ?? null);

            return;
        }
        if ($live && ($live['status'] ?? null) === 'expired') {
            $this->payments->settleClosed($request, PaymentConstants::STATUS_EXPIRED, 'expired');

            return;
        }
        if ($this->isOverdue($request, $live !== null)) {
            $this->payments->settleClosed($request, PaymentConstants::STATUS_EXPIRED, 'expired');
        }
    }

    private function reconcileProduct(string $apiKey, CreemPaymentRequest $request): void
    {
        $readable = true;
        for ($page = 1; $page <= CreemConstants::TRANSACTION_MAX_PAGES; $page++) {
            try {
                $result = $this->api->searchTransactions($apiKey, ['product_id' => $request->provider_product_id, 'page_number' => $page]);
            } catch (CreemApiException $e) {
                Log::warning('[creem-reconcile] transaction search failed', ['id' => $request->id, 'error' => $e->getMessage()]);
                $readable = false;
                break;
            }
            $items = $result['items'] ?? [];
            foreach ($items as $item) {
                if (($item['status'] ?? null) === 'paid') {
                    $this->payments->recordCaptured($item, $request);
                }
            }
            if (! $items || empty($result['pagination']['next_page'])) {
                break;
            }
        }
        $request->refresh();
        if ($request->status === PaymentConstants::STATUS_ACTIVE && $this->isOverdue($request, $readable)) {
            if ($readable && $request->provider_product_id) {
                try {
                    $this->api->archiveProduct($apiKey, $request->provider_product_id);
                } catch (CreemApiException $e) {
                    Log::warning('[creem-reconcile] product archive failed', ['id' => $request->id, 'error' => $e->getMessage()]);
                }
            }
            $this->payments->settleClosed($request, PaymentConstants::STATUS_EXPIRED, 'expired');
        }
    }

    public function reconcile(iterable $requests): void
    {
        $byBusiness = [];
        foreach ($requests as $request) {
            if ($request->status === PaymentConstants::STATUS_ACTIVE && ($request->provider_checkout_id || $request->provider_product_id)) {
                $byBusiness[$request->business_id][] = $request;
            }
        }
        foreach ($byBusiness as $businessId => $list) {
            $apiKey = $this->connections->apiKeyFor($businessId);
            if (! $apiKey) {
                continue;
            }
            Tenant::run($businessId, function () use ($apiKey, $list) {
                foreach ($list as $request) {
                    try {
                        if ($request->usage === PaymentConstants::USAGE_MULTIPLE && $request->provider_product_id) {
                            $this->reconcileProduct($apiKey, $request);
                        } elseif ($request->provider_checkout_id) {
                            $this->reconcileCheckout($apiKey, $request);
                        }
                    } catch (\Throwable $e) {
                        Log::warning('[creem-reconcile] request refresh failed', ['id' => $request->id, 'error' => $e->getMessage()]);
                    }
                }
            });
        }
    }

    public function tick(): array
    {
        $driver = CreemPaymentRequest::query()->getConnection()->getDriverName();
        $active = CreemPaymentRequest::withoutGlobalScopes()->where('status', PaymentConstants::STATUS_ACTIVE)
            ->where(fn ($q) => $q->whereNotNull('provider_checkout_id')->orWhereNotNull('provider_product_id'))
            ->orderByRaw($driver === 'sqlite' ? 'expires_at IS NULL' : 'ISNULL(expires_at)')
            ->orderBy('expires_at')->orderByDesc('created_at')
            ->limit(CreemConstants::RECONCILE_BATCH)->get();
        $this->reconcile($active);

        $stale = CreemWebhookEvent::where('status', PaymentConstants::WEBHOOK_RECEIVED)
            ->where('created_at', '<', now()->subSeconds(CreemConstants::WEBHOOK_STALE_AFTER_SECS))
            ->orderBy('created_at')->limit(50)->get();
        foreach ($stale as $row) {
            $this->webhooks->process($row);
        }

        return ['requests' => $active->count(), 'webhooks' => $stale->count()];
    }
}
