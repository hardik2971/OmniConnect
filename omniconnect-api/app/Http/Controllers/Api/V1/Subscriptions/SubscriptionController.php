<?php

namespace App\Http\Controllers\Api\V1\Subscriptions;

use App\Http\Controllers\Controller;
use App\Models\Subscription;
use App\Services\Subscriptions\BillingException;
use App\Services\Subscriptions\CreemBillingClient;
use App\Services\Subscriptions\CreemBillingService;
use App\Services\Subscriptions\EntitlementService;
use App\Services\Subscriptions\InvoiceService;
use App\Services\Subscriptions\PlanCatalog;
use App\Services\Subscriptions\ShopifyBillingService;
use App\Services\Subscriptions\SubscriptionService;
use App\Support\ApiResponse;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/** /subscriptions — platform plans, checkout, lifecycle, invoices, gateway webhooks. */
class SubscriptionController extends Controller
{
    public function __construct(
        private readonly SubscriptionService $subscriptions,
        private readonly EntitlementService $entitlements,
    ) {}

    private function fail(BillingException $e): JsonResponse
    {
        return ApiResponse::error($e->getMessage(), $e->status, $e->data !== null ? ['data' => $e->data] : []);
    }

    // ── Public ────────────────────────────────────────────────────────────────

    public function plans(): JsonResponse
    {
        return ApiResponse::success($this->subscriptions->plans(), 'Plans retrieved successfully');
    }

    /** Razorpay platform-subscription webhook (X-Razorpay-Signature over the raw body). */
    public function webhook(Request $request): JsonResponse
    {
        $signature = $request->header('X-Razorpay-Signature');
        if (! $signature) {
            return ApiResponse::error('Missing webhook signature.', 401);
        }
        $raw = $request->getContent();
        if (! config('services.razorpay.webhook_secret')) {
            return ApiResponse::error('Razorpay webhook is not configured', 501);
        }
        if (! $this->subscriptions->verifyWebhookSignature($raw, $signature)) {
            return ApiResponse::error('Invalid webhook signature.', 401);
        }
        $body = json_decode($raw, true);
        if (! is_array($body) || empty($body['event'])) {
            return ApiResponse::error('Invalid webhook payload.', 400);
        }

        try {
            $processed = $this->subscriptions->handleWebhookEvent(
                (string) $body['event'],
                (array) ($body['payload'] ?? []),
                $request->header('X-Razorpay-Event-Id')
            );
        } catch (\Throwable $e) {
            Log::error('[Subscription] Razorpay webhook processing failed', ['error' => $e->getMessage()]);

            return ApiResponse::error('Webhook processing failed.', 500);
        }

        return ApiResponse::success(['received' => true, 'duplicate' => ! $processed], 'Webhook received.');
    }

    /** Creem billing webhook (`creem-signature` HMAC over the raw body). Answers 200 for foreign events. */
    public function creemWebhook(Request $request, CreemBillingClient $creem, CreemBillingService $service): JsonResponse
    {
        $raw = $request->getContent();
        if (! config('services.creem.webhook_secret')) {
            return ApiResponse::error('Creem webhook is not configured', 501);
        }
        if (! $creem->verifyWebhookSignature($raw, $request->header('creem-signature'))) {
            return ApiResponse::error('Invalid webhook signature.', 401);
        }
        try {
            $service->processWebhook((array) json_decode($raw, true));
        } catch (\Throwable $e) {
            Log::error('[Subscription] Creem billing webhook processing failed', ['error' => $e->getMessage()]);
        }

        return ApiResponse::success(['received' => true], 'Received.');
    }

    // ── Any member ───────────────────────────────────────────────────────────

    public function access(): JsonResponse
    {
        return ApiResponse::success($this->subscriptions->accessStatus(Tenant::idOrFail()), 'Access status retrieved.');
    }

    public function entitlements(): JsonResponse
    {
        return ApiResponse::success($this->entitlements->resolve(Tenant::idOrFail()), 'Entitlements retrieved.');
    }

    /** GET /subscriptions/tiers — the plans page: tiers, limits, features, prices, what can be bought. */
    public function tiers(): JsonResponse
    {
        return ApiResponse::success($this->subscriptions->tiers(Tenant::idOrFail()), 'Plans retrieved.');
    }

    /** GET /subscriptions/change-preview?plan_name=&billing_cycle= — what a switch would do. */
    public function changePreview(Request $request): JsonResponse
    {
        $data = $request->validate(array_intersect_key($this->planRules($request), array_flip(['plan_name', 'billing_cycle'])));

        return ApiResponse::success($this->subscriptions->changePreview(Tenant::idOrFail(), $data['plan_name'], $data['billing_cycle']), 'Preview ready.');
    }

    // ── Billing managers ─────────────────────────────────────────────────────

    public function current(): JsonResponse
    {
        return ApiResponse::success($this->subscriptions->current(Tenant::idOrFail()), 'Subscription retrieved successfully');
    }

    public function usage(): JsonResponse
    {
        return ApiResponse::success($this->entitlements->usage(Tenant::idOrFail()), 'Usage retrieved.');
    }

    public function paymentMethod(): JsonResponse
    {
        return ApiResponse::success($this->subscriptions->paymentMethod(Tenant::idOrFail()), 'Payment method retrieved.');
    }

    public function payments(Request $request): JsonResponse
    {
        $perPage = min(max((int) $request->query('per_page', $request->query('perPage', 20)), 1), 100);

        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(['paid', 'failed', 'refunded'])],
        ]);
        $page = $this->subscriptions->payments(Tenant::idOrFail(), $perPage, $filters);
        $subs = Subscription::system()->withTrashed()
            ->whereIn('id', collect($page->items())->pluck('subscription_id')->filter()->unique()->values())
            ->get(['id', 'plan_name', 'billing_cycle', 'provider'])->keyBy('id');

        // Each payment carries the plan it paid for, so the invoice list can name it.
        return ApiResponse::paginated($page, 'Payment history retrieved successfully', fn ($p) => $p->toArray() + [
            'plan_name' => $subs->get($p->subscription_id)?->plan_name,
            'billing_cycle' => $subs->get($p->subscription_id)?->billing_cycle,
            'provider' => $subs->get($p->subscription_id)?->provider,
        ]);
    }

    private function planRules(?Request $request = null): array
    {
        // "yearly" is accepted as an alias of the canonical "annual"; currency is case-insensitive.
        if ($request?->input('billing_cycle') === 'yearly') {
            $request->merge(['billing_cycle' => 'annual']);
        }
        if (is_string($request?->input('currency'))) {
            $request->merge(['currency' => strtoupper($request->input('currency'))]);
        }

        return [
            'plan_name' => ['required', Rule::in(PlanCatalog::PLAN_NAMES)],
            'billing_cycle' => ['required', Rule::in(PlanCatalog::BILLING_CYCLES)],
            'quantity' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'currency' => ['sometimes', 'nullable', Rule::in(PlanCatalog::CURRENCIES)],
            'notify_email' => ['sometimes', 'nullable', 'email'],
            'notify_phone' => ['sometimes', 'nullable', 'string', 'max:20'],
        ];
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate($this->planRules($request));
        try {
            $result = $this->subscriptions->create(
                Tenant::idOrFail(), $data['plan_name'], $data['billing_cycle'], (int) ($data['quantity'] ?? 1),
                $data['notify_email'] ?? $request->user()?->email, $data['notify_phone'] ?? null, $data['currency'] ?? null,
            );
        } catch (BillingException $e) {
            return $this->fail($e);
        }

        return ApiResponse::success($result, 'Subscription created successfully. Redirect user to the payment link.');
    }

    public function change(Request $request): JsonResponse
    {
        $data = $request->validate($this->planRules($request));
        try {
            $result = $this->subscriptions->change(
                Tenant::idOrFail(), $data['plan_name'], $data['billing_cycle'], (int) ($data['quantity'] ?? 1),
                $data['notify_email'] ?? $request->user()?->email, $data['notify_phone'] ?? null, $data['currency'] ?? null,
            );
        } catch (BillingException $e) {
            return $this->fail($e);
        }

        return ApiResponse::success($result, 'Subscription change created. Complete payment to activate the new plan.');
    }

    public function cancelPendingChange(): JsonResponse
    {
        $this->subscriptions->cancelPendingChange(Tenant::idOrFail());

        return ApiResponse::success(['cancelled' => true], 'Pending change cancelled.');
    }

    public function cancel(Request $request): JsonResponse
    {
        $data = $request->validate(['cancel_at_cycle_end' => ['sometimes', 'boolean']]);
        $atCycleEnd = (bool) ($data['cancel_at_cycle_end'] ?? true);
        try {
            $subscription = $this->subscriptions->cancel(Tenant::idOrFail(), $atCycleEnd);
        } catch (BillingException $e) {
            return $this->fail($e);
        }

        return ApiResponse::success($subscription, $atCycleEnd
            ? 'Subscription will be cancelled at the end of the current billing cycle.'
            : 'Subscription cancelled immediately.');
    }

    public function verifyCreemPayment(Request $request, CreemBillingService $creem): JsonResponse
    {
        $data = $request->validate([
            'subscription_id' => ['required', 'string', 'min:1'],
            'checkout_id' => ['sometimes', 'nullable', 'string'],
            'order_id' => ['sometimes', 'nullable', 'string'],
            'customer_id' => ['sometimes', 'nullable', 'string'],
            'product_id' => ['sometimes', 'nullable', 'string'],
            'request_id' => ['sometimes', 'nullable', 'string'],
            'signature' => ['sometimes', 'nullable', 'string'],
        ]);
        try {
            $subscription = $creem->verifyAndRecord(Tenant::idOrFail(), $data);
        } catch (BillingException $e) {
            return $this->fail($e);
        }

        return ApiResponse::success(['verified' => true, 'subscription' => $subscription], 'Payment verified successfully.');
    }

    public function verifyShopifyPayment(Request $request, ShopifyBillingService $shopify): JsonResponse
    {
        $data = $request->validate(['subscription_id' => ['required', 'string', 'min:1', 'max:64']]);
        try {
            $subscription = $shopify->verifyAndRecord(Tenant::idOrFail(), $data['subscription_id']);
        } catch (BillingException $e) {
            return $this->fail($e);
        }

        return ApiResponse::success(['verified' => true, 'subscription' => $subscription], 'Payment verified successfully.');
    }

    public function creemPortal(CreemBillingService $creem): JsonResponse
    {
        try {
            $url = $creem->portalUrl(Tenant::idOrFail());
        } catch (BillingException $e) {
            return $this->fail($e);
        }

        return $url
            ? ApiResponse::success(['url' => $url], 'Portal link created.')
            : ApiResponse::error('No Creem customer to manage yet.', 404);
    }

    public function invoiceUrl(string $paymentId): JsonResponse
    {
        $businessId = Tenant::idOrFail();
        if (! $this->subscriptions->findPayment($businessId, $paymentId)) {
            return ApiResponse::error('Invoice not available for this payment.', 404);
        }
        $url = $this->subscriptions->invoiceUrl($businessId, $paymentId);

        return $url
            ? ApiResponse::success(['url' => $url], 'Invoice URL retrieved.')
            : ApiResponse::error('Invoice not available for this payment.', 404);
    }

    /** Structured invoice data (JSON); `?format=html` renders it, `&download=1` as an attachment; `?format=pdf` downloads a PDF. */
    public function invoice(Request $request, string $paymentId, InvoiceService $invoices): Response
    {
        $payment = $this->subscriptions->findPayment(Tenant::idOrFail(), $paymentId);
        if (! $payment) {
            return ApiResponse::error('Invoice not found for this payment.', 404);
        }
        if ($request->query('format') === 'pdf') {
            try {
                $pdf = $invoices->pdf($payment);
            } catch (BillingException $e) {
                return ApiResponse::error($e->getMessage(), $e->status);
            }

            return response($pdf['content'], 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'attachment; filename="'.$pdf['file_name'].'"',
                'Cache-Control' => 'private, no-store',
            ]);
        }
        $data = $invoices->data($payment);
        if ($request->query('format') !== 'html') {
            return ApiResponse::success($data, 'Invoice data retrieved.');
        }
        $response = response($invoices->html($data), 200, ['Content-Type' => 'text/html; charset=UTF-8']);
        if ($request->boolean('download')) {
            $response->headers->set('Content-Disposition', 'attachment; filename="'.$data['invoice_number'].'.html"');
        }

        return $response;
    }

    /** POST /subscriptions/payments/{paymentId}/invoice/email — sends the invoice again. */
    public function emailInvoice(string $paymentId, InvoiceService $invoices): JsonResponse
    {
        $payment = $this->subscriptions->findPayment(Tenant::idOrFail(), $paymentId);
        if (! $payment) {
            return ApiResponse::error('Invoice not found for this payment.', 404);
        }
        try {
            $to = $invoices->email($payment);
        } catch (BillingException $e) {
            return ApiResponse::error($e->getMessage(), $e->status);
        }

        return ApiResponse::success(['sent_to' => $to], 'Invoice sent to '.$to.'.');
    }

    public function verifyPayment(Request $request): JsonResponse
    {
        $data = $request->validate([
            'razorpay_payment_id' => ['required', 'string'],
            'razorpay_signature' => ['required', 'string'],
            'razorpay_subscription_id' => ['required_without:razorpay_order_id', 'nullable', 'string'],
            'razorpay_order_id' => ['required_without:razorpay_subscription_id', 'nullable', 'string'],
        ]);
        if (! config('services.razorpay.key_secret')) {
            return ApiResponse::error('Razorpay is not configured', 501);
        }
        $result = $this->subscriptions->verifyPayment($data);
        if ($result === null) {
            return ApiResponse::error('Payment signature verification failed.', 401);
        }

        return ApiResponse::success(['verified' => true, 'starts_at' => $result['starts_at']], 'Payment verified successfully.');
    }
}
