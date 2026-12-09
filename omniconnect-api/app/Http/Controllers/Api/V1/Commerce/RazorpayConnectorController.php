<?php

namespace App\Http\Controllers\Api\V1\Commerce;

use App\Http\Controllers\Controller;
use App\Jobs\Payments\ProcessRazorpayWebhookEvent;
use App\Models\Business;
use App\Models\RazorpayPaymentRequest;
use App\Services\Payments\PaymentConstants;
use App\Services\Payments\PaymentsUtil;
use App\Services\Payments\RazorpayConnectionService;
use App\Services\Payments\RazorpayPaymentService;
use App\Services\Payments\RazorpayWebhookService;
use App\Support\ApiResponse;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/** Connectors → Razorpay: the merchant's own Razorpay account (keys + webhook). */
class RazorpayConnectorController extends Controller
{
    use Concerns;

    public function __construct(
        private RazorpayConnectionService $connections,
        private RazorpayPaymentService $payments,
    ) {}

    public function status(): JsonResponse
    {
        return ApiResponse::success($this->connections->status(Tenant::idOrFail()), 'Razorpay connection status.');
    }

    public function setup(): JsonResponse
    {
        return ApiResponse::success([
            'webhook_url' => rtrim((string) config('app.url'), '/').'/api/v1/connectors/razorpay/webhook',
            'webhook_events' => PaymentConstants::RAZORPAY_WEBHOOK_EVENTS,
        ], 'Razorpay setup details.');
    }

    public function connect(Request $request): JsonResponse
    {
        $data = $request->validate([
            'key_id' => ['required', 'string', 'regex:/^rzp_(test|live)_[A-Za-z0-9]+$/'],
            'key_secret' => ['required', 'string', 'min:8', 'max:255'],
            'webhook_secret' => ['required', 'string', 'min:1', 'max:255'],
        ]);
        $businessId = Tenant::idOrFail();
        if ($blocked = $this->entitlementBlock($businessId, 'integration:razorpay')) {
            return $blocked;
        }
        // Switching to a different Razorpay account closes what the old one issued, while its keys are still stored.
        $result = $this->connections->connect($businessId, $data,
            fn (string $id) => $this->payments->closeActiveForAccount($id, 'account_changed'));

        return $result['ok'] ? ApiResponse::success($result['status'], 'Razorpay account connected.') : $this->fail($result);
    }

    public function recheck(): JsonResponse
    {
        $result = $this->connections->recheck(Tenant::idOrFail());

        return $result['ok'] ? ApiResponse::success($result['status'], 'Razorpay connection rechecked.') : $this->fail($result);
    }

    public function disconnect(): JsonResponse
    {
        $businessId = Tenant::idOrFail();
        $this->payments->closeActiveForAccount($businessId, 'disconnected');
        $this->connections->disconnect($businessId);

        return ApiResponse::success($this->connections->status($businessId), 'Razorpay account disconnected.');
    }

    /** POST /connectors/razorpay/webhook — public; verified with the merchant's webhook secret. */
    public function webhook(Request $request, RazorpayWebhookService $webhooks): JsonResponse
    {
        $raw = (string) $request->getContent();
        $result = $webhooks->intake($raw, $request->header('X-Razorpay-Signature'), $request->header('X-Razorpay-Event-Id'));

        if ($result['status'] === 'invalid') {
            Log::warning('[razorpay-webhook] rejected delivery (bad payload or signature)');

            return ApiResponse::error('Invalid signature.', 401);
        }
        if ($result['status'] === 'accepted') {
            ProcessRazorpayWebhookEvent::dispatch($result['row']->id);
        }

        return ApiResponse::success(['status' => $result['status']], 'OK');
    }

    /**
     * GET /connectors/razorpay/requests/{id}/public-status — public (the payer has no session). Razorpay
     * sends the buyer to /pay/complete?request={id} after a payment link; this reports what our records say
     * (updated by the verified webhook), never what the redirect claims.
     */
    public function publicStatus(string $id): JsonResponse
    {
        $r = RazorpayPaymentRequest::withoutGlobalScopes()->find($id);
        if (! $r) {
            return ApiResponse::error('Payment not found.', 404);
        }

        return ApiResponse::success(PaymentsUtil::publicStatus('razorpay', (string) $r->status, (int) $r->payments_count, $r->amount_paise,
            (int) $r->amount_received_paise, (string) ($r->currency ?: 'INR'), $r->description,
            Business::query()->whereKey($r->business_id)->value('name'), $r->paid_at), 'Payment status fetched.');
    }
}
