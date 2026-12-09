<?php

namespace App\Http\Controllers\Api\V1\Commerce;

use App\Http\Controllers\Controller;
use App\Jobs\Payments\ProcessCreemWebhookEvent;
use App\Models\Business;
use App\Models\CreemPaymentRequest;
use App\Services\Payments\CreemApiService;
use App\Services\Payments\CreemConnectionService;
use App\Services\Payments\CreemConstants;
use App\Services\Payments\CreemPaymentService;
use App\Services\Payments\CreemWebhookService;
use App\Services\Payments\PaymentsUtil;
use App\Support\ApiResponse;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

/** Connectors → Creem: the merchant's own Creem account (API key, container products, webhook, return URL). */
class CreemConnectorController extends Controller
{
    use Concerns;

    public function __construct(
        private CreemConnectionService $connections,
        private CreemPaymentService $payments,
    ) {}

    public function status(): JsonResponse
    {
        return ApiResponse::success($this->connections->status(Tenant::idOrFail()), 'Creem connection status.');
    }

    public function setup(): JsonResponse
    {
        return ApiResponse::success([
            'webhook_url' => rtrim((string) config('app.url'), '/').'/api/v1/connectors/creem/webhook',
            'webhook_events' => CreemConstants::WEBHOOK_EVENTS,
        ], 'Creem setup details.');
    }

    public function connect(Request $request): JsonResponse
    {
        $data = $request->validate([
            'api_key' => ['required', 'string', 'regex:/^creem_(test_)?[A-Za-z0-9_-]+$/'],
            'webhook_secret' => ['required', 'string', 'min:1', 'max:255'],
            'currency' => ['required', Rule::in(CreemConstants::CURRENCIES)],
            'tax_mode' => ['required', Rule::in(CreemConstants::TAX_MODES)],
            'tax_categories' => ['required', 'array', 'min:1'],
            'tax_categories.*' => [Rule::in(CreemConstants::TAX_CATEGORIES)],
        ]);
        $businessId = Tenant::idOrFail();
        if ($blocked = $this->entitlementBlock($businessId, 'integration:creem')) {
            return $blocked;
        }
        $result = $this->connections->connect($businessId, $data,
            fn (string $id) => $this->payments->closeActiveForAccount($id, 'account_changed'));

        return $result['ok'] ? ApiResponse::success($result['status'], 'Creem account connected.') : $this->fail($result);
    }

    public function recheck(): JsonResponse
    {
        $result = $this->connections->recheck(Tenant::idOrFail());

        return $result['ok'] ? ApiResponse::success($result['status'], 'Creem connection rechecked.') : $this->fail($result);
    }

    public function disconnect(): JsonResponse
    {
        $businessId = Tenant::idOrFail();
        $this->payments->closeActiveForAccount($businessId, 'disconnected');
        $this->connections->disconnect($businessId);

        return ApiResponse::success($this->connections->status($businessId), 'Creem account disconnected.');
    }

    /** POST /connectors/creem/webhook — public; `creem-signature` = HMAC-SHA256 hex of the raw body. */
    public function webhook(Request $request, CreemWebhookService $webhooks): JsonResponse
    {
        $result = $webhooks->intake((string) $request->getContent(), $request->header('creem-signature'));

        if ($result['status'] === 'invalid') {
            Log::warning('[creem-webhook] rejected delivery (bad payload or signature)');

            return ApiResponse::error('Invalid signature.', 401);
        }
        if ($result['status'] === 'accepted') {
            ProcessCreemWebhookEvent::dispatch($result['row']->id);
        }

        return ApiResponse::success(['status' => $result['status']], 'OK');
    }

    /** GET /connectors/creem/return — Creem's success_url; verified against the merchant's API key. */
    public function paymentReturn(Request $request, CreemApiService $api): RedirectResponse
    {
        $params = $request->query();
        $confirmed = false;
        try {
            $paymentRequest = ! empty($params['request_id']) && is_string($params['request_id'])
                ? CreemPaymentRequest::withoutGlobalScopes()->find($params['request_id']) : null;
            if ($paymentRequest && ! empty($params['checkout_id'])) {
                $apiKey = $this->connections->apiKeyFor($paymentRequest->business_id);
                if ($apiKey && CreemConnectionService::verifyRedirectSignature($apiKey, $params)) {
                    $checkout = $api->getCheckout($apiKey, (string) $params['checkout_id']);
                    $transaction = ($checkout['status'] ?? null) === 'completed'
                        ? CreemPaymentService::transactionFromCheckout($checkout, $paymentRequest) : null;
                    if ($transaction) {
                        $this->payments->recordCaptured($transaction, $paymentRequest, $checkout['id'] ?? null);
                        $confirmed = true;
                    }
                } else {
                    Log::warning('[creem-return] redirect signature did not verify', ['request' => $paymentRequest->id]);
                }
            }
        } catch (\Throwable $e) {
            Log::error('[creem-return] handling failed', ['error' => $e->getMessage()]);
        }
        $frontend = rtrim((string) config('services.frontend_url'), '/');
        // The page re-checks ?request= through publicStatus(), so a webhook that lands later still shows as paid.
        $query = ['provider' => 'creem', 'status' => $confirmed ? 'paid' : 'pending'];
        if (isset($paymentRequest) && $paymentRequest) {
            $query['request'] = $paymentRequest->id;
        }

        return redirect()->away($frontend.CreemConstants::PAYMENT_COMPLETE_PATH.'?'.http_build_query($query));
    }

    /**
     * GET /connectors/creem/requests/{id}/public-status — public (the payer has no session). Keyed by the
     * request UUID from the return redirect; returns only what the payer already saw at checkout.
     */
    public function publicStatus(string $id): JsonResponse
    {
        $r = CreemPaymentRequest::withoutGlobalScopes()->find($id);
        if (! $r) {
            return ApiResponse::error('Payment not found.', 404);
        }

        return ApiResponse::success(PaymentsUtil::publicStatus('creem', (string) $r->status, (int) $r->payments_count, $r->amount_cents,
            (int) $r->amount_received_cents, (string) $r->currency, $r->description,
            Business::query()->whereKey($r->business_id)->value('name'), $r->paid_at), 'Payment status fetched.');
    }
}
