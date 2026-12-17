<?php

namespace App\Http\Controllers\Api\V1\Shopify;

use App\Http\Controllers\Controller;
use App\Jobs\Shopify\ProcessShopifyWebhookJob;
use App\Models\ShopifyOrder;
use App\Models\ShopifyWebhookReceipt;
use App\Services\Analytics\AnalyticsSupport;
use App\Services\Shopify\ShopifyAddonService;
use App\Services\Shopify\ShopifyAutomationService;
use App\Services\Shopify\ShopifyCommerceService;
use App\Services\Shopify\ShopifyConfig;
use App\Services\Shopify\ShopifyException;
use App\Services\Shopify\ShopifyOrderService;
use App\Services\Shopify\ShopifyProductService;
use App\Services\Shopify\ShopifyService;
use App\Services\Shopify\ShopifySettingsService;
use App\Services\Shopify\ShopifyTemplatesService;
use App\Services\Shopify\ShopifyWebhookService;
use App\Support\ApiResponse;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class ShopifyController extends Controller
{
    public function __construct(private ShopifyService $shopify) {}

    private function guard(callable $fn): JsonResponse
    {
        try {
            return $fn();
        } catch (ShopifyException $e) {
            return ApiResponse::error($e->getMessage(), $e->status >= 500 && $e->status !== 501 ? 502 : $e->status);
        }
    }

    private function installFailedUrl(): string
    {
        return ShopifyConfig::frontendUrl().'/shopify/finish?error=1';
    }

    // ─── OAuth ───────────────────────────────────────────────────────────────

    /** GET /install — the app's App URL (Shopify admin, HMAC-signed query). Redirects straight to consent. */
    public function install(Request $request): RedirectResponse
    {
        try {
            return redirect()->away($this->shopify->resolveInstallRedirect($request->query()));
        } catch (\Throwable $e) {
            Log::warning('[Shopify] install entry rejected', ['error' => $e->getMessage()]);

            return redirect()->away($this->installFailedUrl());
        }
    }

    /**
     * GET /connect — where "Connect Shopify" sends the merchant. With ?shop= the signed consent
     * URL for that store; otherwise the App Store listing (installs must start on Shopify).
     */
    public function connect(Request $request): JsonResponse
    {
        return $this->guard(function () use ($request) {
            if ($shop = $request->query('shop')) {
                $url = $this->shopify->buildConsentUrl(ShopifyConfig::normalizeShopDomain((string) $shop));

                return ApiResponse::success(['url' => $url], 'Authorization URL generated.');
            }
            if ($url = ShopifyConfig::appStoreUrl()) {
                return ApiResponse::success(['url' => $url], 'Shopify install URL generated.');
            }
            if (! ShopifyConfig::isConfigured()) {
                throw ShopifyException::notConfigured();
            }

            return ApiResponse::error('To connect your store, install '.config('app.name').' from your Shopify admin (Settings → Apps) or the Shopify App Store, or pass your .myshopify.com domain as ?shop=. Your store connects automatically once it is installed.', 400);
        });
    }

    /** GET /reconnect — consent URL for the already-connected store (grant new scopes). */
    public function reconnect(): JsonResponse
    {
        return $this->guard(fn () => ApiResponse::success(['url' => $this->shopify->buildReconnectUrl(Tenant::idOrFail())], 'Authorization URL generated.'));
    }

    /** GET /callback — Shopify redirects here after consent; hands the browser a claim token. */
    public function callback(Request $request): RedirectResponse
    {
        $query = $request->query();
        if (! empty($query['error']) || empty($query['code']) || empty($query['state']) || empty($query['shop'])) {
            return redirect()->away($this->installFailedUrl());
        }
        try {
            [$shop, $claimToken] = $this->shopify->handleCallback($query);

            return redirect()->away(ShopifyConfig::frontendUrl().'/shopify/finish?'.http_build_query(['shop' => $shop, 'token' => $claimToken]));
        } catch (\Throwable $e) {
            Log::error('[Shopify] OAuth callback failed', ['shop' => $query['shop'] ?? null, 'error' => $e->getMessage()]);

            return redirect()->away($this->installFailedUrl());
        }
    }

    /** POST /claim {token} — bind the just-authorized store to the current business. */
    public function claim(Request $request, ShopifyTemplatesService $templates): JsonResponse
    {
        $data = $request->validate(['token' => ['required', 'string']]);

        return $this->guard(function () use ($data, $request, $templates) {
            $shop = $this->shopify->claimPendingConnection(Tenant::idOrFail(), trim($data['token']));
            // Post-connect setup: create + submit the automation templates (best-effort).
            try {
                $business = $request->attributes->get('business');
                if ($business && $business->isChannelConnected()) {
                    $templates->ensure($business);
                }
            } catch (\Throwable $e) {
                Log::warning('[Shopify] template provisioning after claim failed', ['error' => $e->getMessage()]);
            }

            // First copy of past orders (best-effort; needs read_orders).
            app(ShopifyOrderService::class)->startAfterConnect(Tenant::idOrFail());

            return ApiResponse::success(['shop_domain' => $shop], 'Shopify store connected.');
        });
    }

    // ─── Connection ──────────────────────────────────────────────────────────

    public function status(): JsonResponse
    {
        return ApiResponse::success($this->shopify->getConnectionStatus(Tenant::idOrFail()), 'Shopify connection status retrieved.');
    }

    public function disconnect(): JsonResponse
    {
        return $this->guard(function () {
            $this->shopify->disconnect(Tenant::idOrFail());

            return ApiResponse::success(null, 'Shopify store disconnected.');
        });
    }

    // ─── Webhook receiver ────────────────────────────────────────────────────

    /**
     * POST /webhook — HMAC over the raw body (X-Shopify-Hmac-Sha256), idempotent by
     * X-Shopify-Webhook-Id; acks fast and processes on the queue.
     */
    public function webhook(Request $request): JsonResponse
    {
        $raw = $request->getContent();
        $topic = (string) $request->header('X-Shopify-Topic', '');
        $shop = strtolower(trim((string) $request->header('X-Shopify-Shop-Domain', '')));
        if (! ShopifyWebhookService::verifyHmac($raw, $request->header('X-Shopify-Hmac-Sha256'))) {
            Log::warning('[Shopify webhook] rejected — invalid HMAC', ['topic' => $topic, 'shop' => $shop]);

            return ApiResponse::error('Invalid webhook signature.', 401);
        }

        $webhookId = (string) $request->header('X-Shopify-Webhook-Id', '');
        if ($webhookId !== '') {
            $inserted = ShopifyWebhookReceipt::query()->insertOrIgnore([
                'id' => (string) Str::uuid(), 'webhook_id' => mb_substr($webhookId, 0, 128),
                'topic' => mb_substr($topic, 0, 64), 'shop_domain' => $shop ?: null, 'received_at' => now(),
            ]);
            if (! $inserted) {
                return ApiResponse::success(['duplicate' => true], 'Webhook already processed.');
            }
        }

        $payload = json_decode($raw, true);
        ProcessShopifyWebhookJob::dispatch($topic, $shop, is_array($payload) ? $payload : [], $request->header('X-Shopify-Triggered-At'));

        return ApiResponse::success(null, 'Webhook received.');
    }

    // ─── Commerce ────────────────────────────────────────────────────────────

    public function orders(Request $request, ShopifyCommerceService $commerce): JsonResponse
    {
        return ApiResponse::paginated($commerce->listOrders($request->query()), 'Shopify orders fetched.', fn ($r) => $commerce->transformOrder($r));
    }

    /** GET /orders/{id} — one order with items, totals, addresses and whether it can be fulfilled from here. */
    public function showOrder(string $id, ShopifyOrderService $orders, ShopifyCommerceService $commerce): JsonResponse
    {
        return ApiResponse::success($orders->detail(ShopifyOrder::query()->findOrFail($id), $commerce), 'Shopify order fetched.');
    }

    /** POST /orders/{id}/fulfil {tracking_number?, tracking_company?, tracking_url?, notify_customer?} */
    public function fulfilOrder(Request $request, string $id, ShopifyOrderService $orders, ShopifyCommerceService $commerce): JsonResponse
    {
        $data = $request->validate([
            'tracking_number' => ['nullable', 'string', 'max:255'],
            'tracking_company' => ['nullable', 'string', 'max:255'],
            'tracking_url' => ['nullable', 'url:https,http', 'max:2048'],
            'notify_customer' => ['nullable', 'boolean'],
        ]);
        $order = ShopifyOrder::query()->findOrFail($id);

        return $this->guard(fn () => ApiResponse::success($orders->detail($orders->fulfil($order, $data), $commerce), 'Order marked as fulfilled in Shopify.'));
    }

    /** GET /orders/sync — progress of the copy of past orders. */
    public function ordersSyncStatus(ShopifyOrderService $orders): JsonResponse
    {
        return ApiResponse::success($orders->syncStatus(Tenant::idOrFail()));
    }

    /** POST /orders/sync — copy past orders (Shopify lists the last 60 days). */
    public function syncOrders(ShopifyOrderService $orders): JsonResponse
    {
        if (! $c = $this->shopify->connectionFor(Tenant::idOrFail())) {
            return ApiResponse::error('Connect your store first.', 409);
        }
        try {
            $orders->start($c);
        } catch (ShopifyException $e) {
            return ApiResponse::error($e->getMessage(), 409);
        }

        return ApiResponse::success($orders->syncStatus($c->business_id), 'Orders are being copied.');
    }

    public function abandonedCheckouts(Request $request, ShopifyCommerceService $commerce): JsonResponse
    {
        return ApiResponse::paginated($commerce->listAbandonedCheckouts($request->query()), 'Shopify abandoned checkouts fetched.', fn ($r) => $commerce->transformCheckout($r));
    }

    /** ?from_date&to_date (business days); without them, all time. */
    public function stats(Request $request, ShopifyCommerceService $commerce): JsonResponse
    {
        $range = [];
        if ($request->filled('from_date') || $request->filled('to_date')) {
            [$from, $to] = AnalyticsSupport::parseRange($request->only(['from_date', 'to_date']));
            $range = ['from' => $from->utc(), 'to' => $to->utc()];
        }

        return ApiResponse::success($commerce->stats($range), 'Shopify stats fetched.');
    }

    // ─── Settings ────────────────────────────────────────────────────────────

    public function getSettings(ShopifySettingsService $settings): JsonResponse
    {
        return ApiResponse::success($settings->get(), 'Shopify settings fetched.');
    }

    public function products(ShopifyProductService $products): JsonResponse
    {
        return ApiResponse::success($products->status(Tenant::idOrFail()));
    }

    public function syncProducts(ShopifyProductService $products): JsonResponse
    {
        if (! $c = $this->shopify->connectionFor(Tenant::idOrFail())) {
            return ApiResponse::error('Connect your store first.', 409);
        }
        try {
            $products->start($c);
        } catch (ShopifyException $e) {
            return ApiResponse::error($e->getMessage(), 409);
        }

        return ApiResponse::success($products->status($c->business_id), 'Products are being copied.');
    }

    public function updateSettings(Request $request, ShopifySettingsService $settings, ShopifyAddonService $addon): JsonResponse
    {
        $rules = array_fill_keys(ShopifySettingsService::BOOLEAN_KEYS, ['sometimes', 'boolean']);
        $rules['abandoned_cart_delay_minutes'] = ['sometimes', 'integer'];
        $data = $request->validate($rules);
        if (! $addon->hasAutomationsAccess(Tenant::idOrFail())) {
            return ApiResponse::error(ShopifyConfig::AUTOMATIONS_LOCKED_MESSAGE, 403);
        }
        foreach (ShopifySettingsService::BOOLEAN_KEYS as $key) {
            if (array_key_exists($key, $data)) {
                $data[$key] = (bool) $data[$key];
            }
        }

        return ApiResponse::success($settings->update($data), 'Shopify settings updated.');
    }

    // ─── Templates ───────────────────────────────────────────────────────────

    public function templates(ShopifyTemplatesService $templates): JsonResponse
    {
        return ApiResponse::success(['templates' => $templates->status()], 'Shopify templates fetched.');
    }

    public function provisionTemplates(Request $request, ShopifyTemplatesService $templates): JsonResponse
    {
        return $this->guard(function () use ($request, $templates) {
            [$status, $errors] = $templates->ensure($request->attributes->get('business'));
            $message = $errors ? 'Some Shopify templates could not be created.' : 'Shopify templates created and submitted for approval.';

            return ApiResponse::success(['templates' => $status, 'errors' => (object) $errors], $message);
        });
    }

    public function automationTemplates(ShopifyAutomationService $automation): JsonResponse
    {
        return ApiResponse::success(['templates' => $automation->getAutomationTemplates()], 'Shopify automation templates fetched.');
    }

    public function updateAutomationTemplates(Request $request, ShopifyAutomationService $automation, ShopifyAddonService $addon): JsonResponse
    {
        $data = $request->validate([
            'templates' => ['required', 'array'],
            'templates.*.event_key' => ['required', 'string', 'max:64'],
            'templates.*.mode' => ['sometimes', 'string', 'in:default,custom'],
            'templates.*.template_name' => ['nullable', 'string', 'max:255'],
            'templates.*.variable_mapping' => ['nullable', 'array'],
        ]);
        if (! $addon->hasAutomationsAccess(Tenant::idOrFail())) {
            return ApiResponse::error(ShopifyConfig::AUTOMATIONS_LOCKED_MESSAGE, 403);
        }

        return ApiResponse::success(['templates' => $automation->upsertAutomationTemplates($data['templates'])], 'Shopify automation templates updated.');
    }
}
