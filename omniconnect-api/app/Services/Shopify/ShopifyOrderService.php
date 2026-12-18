<?php

namespace App\Services\Shopify;

use App\Jobs\Shopify\SyncShopifyOrders;
use App\Models\ShopifyConnection;
use App\Models\ShopifyOrder;
use Illuminate\Support\Facades\Log;

/**
 * Past Shopify orders (import through the Admin GraphQL API), the order detail and "mark as fulfilled"
 * (fulfillment orders + fulfillmentCreate). Runs in the current Tenant context.
 *
 * Shopify only lists the last 60 days of orders unless the app has read_all_orders.
 */
class ShopifyOrderService
{
    public const PER_PAGE = 20;

    public const HISTORY_DAYS = 60;

    private const STALLED_MINUTES = 10;

    public const RECONNECT_FULFIL = 'Reconnect your store once and allow managing fulfilments to mark orders as fulfilled from here.';

    public const RECONNECT_IMPORT = 'Reconnect your store once and allow reading orders to copy past orders.';

    /** Fields under Shopify's protected customer data review; left out when the app is not approved for them. */
    private const CUSTOMER_FIELDS = <<<'GQL'
        email phone
        customer { legacyResourceId firstName lastName }
        billingAddress { firstName lastName name company address1 address2 city province zip country countryCodeV2 phone }
        shippingAddress { firstName lastName name company address1 address2 city province zip country countryCodeV2 phone }
        GQL;

    /** Kept well under the 1,000 point single query cost: 20 orders × (25 lines + 3 fulfilments + fields). */
    private const ORDERS_QUERY = <<<'GQL'
        query Orders($first: Int!, $after: String) {
          orders(first: $first, after: $after, sortKey: CREATED_AT, reverse: true) {
            pageInfo { hasNextPage endCursor }
            nodes {
              legacyResourceId name createdAt cancelledAt cancelReason note tags
              displayFinancialStatus displayFulfillmentStatus currencyCode paymentGatewayNames statusPageUrl
              totalPriceSet { shopMoney { amount } }
              subtotalPriceSet { shopMoney { amount } }
              totalTaxSet { shopMoney { amount } }
              totalShippingPriceSet { shopMoney { amount } }
              totalDiscountsSet { shopMoney { amount } }
              %CUSTOMER%
              lineItems(first: 25) { nodes { title quantity sku variantTitle originalUnitPriceSet { shopMoney { amount } } image { url } } }
              fulfillments(first: 3) { trackingInfo(first: 1) { number url company } }
            }
          }
        }
        GQL;

    private const FULFILLMENT_ORDERS_QUERY = <<<'GQL'
        query FulfillmentOrders($id: ID!) {
          order(id: $id) {
            id displayFulfillmentStatus
            fulfillmentOrders(first: 20) {
              nodes { id status assignedLocation { location { id } } supportedActions { action } }
            }
          }
        }
        GQL;

    private const FULFILLMENT_CREATE = <<<'GQL'
        mutation FulfillmentCreate($fulfillment: FulfillmentInput!) {
          fulfillmentCreate(fulfillment: $fulfillment) {
            fulfillment { id status }
            userErrors { field message }
          }
        }
        GQL;

    public function __construct(private ShopifyService $shopify, private ShopifyWebhookService $orders) {}

    // ─── Import ──────────────────────────────────────────────────────────────

    public function syncStatus(string $businessId): array
    {
        $c = $this->shopify->connectionFor($businessId);
        $running = $c && $this->isRunning($c);

        return [
            'connected' => $c !== null,
            'needs_permission' => $c !== null && ! ShopifyConfig::allows($c->scope, 'import_orders'),
            'syncing' => $running,
            // A run whose worker stopped without a word shows as failed.
            'status' => $c ? ($c->order_sync_status === 'running' && ! $running ? 'failed' : $c->order_sync_status) : null,
            'error' => $c && $c->order_sync_status !== 'idle' && ! $running ? ($c->order_sync_error ?: ($c->order_sync_status === 'running' ? 'The copy stopped before it finished. Try again.' : null)) : null,
            'imported_count' => (int) ($c?->order_sync_count ?? 0),
            'last_synced_at' => $c?->orders_synced_at?->toIso8601String(),
            'history_days' => self::HISTORY_DAYS,
            'orders_count' => ShopifyOrder::query()->count(),
        ];
    }

    public function isRunning(ShopifyConnection $c): bool
    {
        return $c->order_sync_status === 'running' && (bool) $c->order_sync_progress_at?->gt(now()->subMinutes(self::STALLED_MINUTES));
    }

    public function start(ShopifyConnection $c): void
    {
        if (! ShopifyConfig::allows($c->scope, 'import_orders')) {
            throw new ShopifyException(self::RECONNECT_IMPORT, 409);
        }
        $started = now()->startOfSecond();
        $claimed = ShopifyConnection::whereKey($c->id)->where(fn ($q) => $q->where('order_sync_status', '<>', 'running')
            ->orWhereNull('order_sync_progress_at')->orWhere('order_sync_progress_at', '<', now()->subMinutes(self::STALLED_MINUTES)))
            ->update(['order_sync_status' => 'running', 'order_sync_error' => null, 'order_sync_count' => 0,
                'order_sync_started_at' => $started, 'order_sync_progress_at' => $started]);
        if (! $claimed) {
            throw new ShopifyException('Orders are already being copied.', 409);
        }
        SyncShopifyOrders::dispatch($c->business_id, $c->id, $started->timestamp);
    }

    /** First copy right after a store is connected. Never throws. */
    public function startAfterConnect(string $businessId): void
    {
        try {
            if (($c = $this->shopify->connectionFor($businessId)) && ShopifyConfig::allows($c->scope, 'import_orders')) {
                $this->start($c);
            }
        } catch (\Throwable $e) {
            Log::info('[Shopify] first order import not started', ['business_id' => $businessId, 'error' => $e->getMessage()]);
        }
    }

    /**
     * One page of orders, newest first, in the REST (webhook) shape.
     *
     * @return array{0: array, 1: ?string} [orders, next cursor]
     *
     * @throws ShopifyThrottled when Shopify asks us to slow down
     */
    public function page(ShopifyConnection $c, ?string $after): array
    {
        $token = $this->shopify->getAccessToken($c->business_id);
        $run = function (bool $withCustomer) use ($c, $token, $after) {
            $query = str_replace('%CUSTOMER%', $withCustomer ? self::CUSTOMER_FIELDS : '', self::ORDERS_QUERY);

            return $this->call($c, $token, $query, ['first' => self::PER_PAGE, 'after' => $after]);
        };
        $json = $run(true);
        if (! isset($json['data']['orders']) && self::accessDenied($json)) {
            // Not approved for customer data yet: copy the orders without names, emails and addresses.
            $json = $run(false);
        }
        if (! isset($json['data']['orders'])) {
            throw new ShopifyException(self::accessDenied($json) ? self::RECONNECT_IMPORT : 'Shopify did not give the list of orders. Try again later.', 422);
        }
        $o = $json['data']['orders'];

        return [
            array_map(fn ($n) => self::toRestShape($n), $o['nodes'] ?? []),
            ! empty($o['pageInfo']['hasNextPage']) ? $o['pageInfo']['endCursor'] : null,
        ];
    }

    /** Upsert like the webhook does. Sends no WhatsApp message. */
    public function save(ShopifyConnection $c, array $order): void
    {
        $this->orders->upsertOrder($c->shop_domain, $order);
    }

    /** GraphQL order node → the REST payload shape the webhook handler stores. */
    public static function toRestShape(array $n): array
    {
        $money = fn ($set) => $set['shopMoney']['amount'] ?? null;
        $address = fn ($a) => is_array($a) ? [
            'first_name' => $a['firstName'] ?? null, 'last_name' => $a['lastName'] ?? null, 'name' => $a['name'] ?? null,
            'company' => $a['company'] ?? null, 'address1' => $a['address1'] ?? null, 'address2' => $a['address2'] ?? null,
            'city' => $a['city'] ?? null, 'province' => $a['province'] ?? null, 'zip' => $a['zip'] ?? null,
            'country' => $a['country'] ?? null, 'country_code' => $a['countryCodeV2'] ?? null, 'phone' => $a['phone'] ?? null,
        ] : null;
        // The webhooks only send fulfilled, partial, restocked or null (nothing shipped yet).
        $fulfilment = match (strtoupper((string) ($n['displayFulfillmentStatus'] ?? ''))) {
            'FULFILLED' => 'fulfilled',
            'PARTIALLY_FULFILLED' => 'partial',
            'RESTOCKED' => 'restocked',
            default => null, // UNFULFILLED, IN_PROGRESS, ON_HOLD, OPEN, PENDING_FULFILLMENT, SCHEDULED, …
        };
        $tracking = collect($n['fulfillments'] ?? [])->map(fn ($f) => $f['trackingInfo'][0] ?? null)->filter()->first();

        return [
            'id' => (string) ($n['legacyResourceId'] ?? ''),
            'name' => $n['name'] ?? null,
            'email' => $n['email'] ?? null,
            'phone' => $n['phone'] ?? null,
            'created_at' => $n['createdAt'] ?? null,
            'cancelled_at' => $n['cancelledAt'] ?? null,
            'cancel_reason' => isset($n['cancelReason']) ? strtolower((string) $n['cancelReason']) : null,
            'note' => $n['note'] ?? null,
            'tags' => $n['tags'] ?? [],
            'currency' => $n['currencyCode'] ?? null,
            'total_price' => $money($n['totalPriceSet'] ?? null),
            'subtotal_price' => $money($n['subtotalPriceSet'] ?? null),
            'total_tax' => $money($n['totalTaxSet'] ?? null),
            'total_shipping' => $money($n['totalShippingPriceSet'] ?? null),
            'total_discounts' => $money($n['totalDiscountsSet'] ?? null),
            'financial_status' => isset($n['displayFinancialStatus']) ? strtolower((string) $n['displayFinancialStatus']) : null,
            'fulfillment_status' => $fulfilment,
            'payment_gateway_names' => $n['paymentGatewayNames'] ?? [],
            'gateway' => $n['paymentGatewayNames'][0] ?? null,
            'order_status_url' => $n['statusPageUrl'] ?? null,
            'customer' => isset($n['customer']['legacyResourceId'])
                ? ['id' => $n['customer']['legacyResourceId'], 'first_name' => $n['customer']['firstName'] ?? null, 'last_name' => $n['customer']['lastName'] ?? null]
                : null,
            'billing_address' => $address($n['billingAddress'] ?? null),
            'shipping_address' => $address($n['shippingAddress'] ?? null),
            'line_items' => array_map(fn ($li) => [
                'title' => $li['title'] ?? null,
                'quantity' => $li['quantity'] ?? 1,
                'price' => $money($li['originalUnitPriceSet'] ?? null),
                'sku' => $li['sku'] ?? null,
                'variant_title' => $li['variantTitle'] ?? null,
                'image_url' => $li['image']['url'] ?? null,
            ], $n['lineItems']['nodes'] ?? []),
            'fulfillments' => $tracking ? [['tracking_number' => $tracking['number'] ?? null, 'tracking_url' => $tracking['url'] ?? null, 'tracking_company' => $tracking['company'] ?? null]] : [],
        ];
    }

    // ─── Detail ──────────────────────────────────────────────────────────────

    public function detail(ShopifyOrder $order, ShopifyCommerceService $commerce): array
    {
        $c = $this->shopify->connectionFor((string) $order->business_id);

        return $commerce->transformOrder($order) + [
            'details' => $order->details ?? (object) [],
            'shop_domain' => $order->shop_domain,
            'admin_url' => "https://{$order->shop_domain}/admin/orders/{$order->shopify_order_id}",
            'can_fulfil' => self::fulfillable($order) && $c?->shop_domain === $order->shop_domain,
            'fulfil_needs_permission' => $c !== null && ! ShopifyConfig::allows($c->scope, 'fulfil_orders'),
        ];
    }

    public static function fulfillable(ShopifyOrder $order): bool
    {
        return ! $order->cancelled_at && ! in_array($order->fulfillment_status, ['fulfilled', 'restocked'], true);
    }

    // ─── Fulfil ──────────────────────────────────────────────────────────────

    /**
     * Mark everything still open on the order as fulfilled in Shopify.
     *
     * @param  array{tracking_number?: ?string, tracking_company?: ?string, tracking_url?: ?string, notify_customer?: bool}  $data
     */
    public function fulfil(ShopifyOrder $order, array $data): ShopifyOrder
    {
        $c = $this->shopify->connectionFor((string) $order->business_id);
        if (! $c || $c->shop_domain !== $order->shop_domain) {
            throw new ShopifyException('This order belongs to a store that is no longer connected.', 409);
        }
        if (! ShopifyConfig::allows($c->scope, 'fulfil_orders')) {
            throw new ShopifyException(self::RECONNECT_FULFIL, 409);
        }
        if (! self::fulfillable($order)) {
            throw new ShopifyException($order->cancelled_at ? 'This order was cancelled.' : 'This order is already fulfilled.', 422);
        }
        $token = $this->shopify->getAccessToken($c->business_id);

        $json = $this->call($c, $token, self::FULFILLMENT_ORDERS_QUERY, ['id' => "gid://shopify/Order/{$order->shopify_order_id}"]);
        if (self::accessDenied($json)) {
            throw new ShopifyException(self::RECONNECT_FULFIL, 409);
        }
        if (! array_key_exists('order', $json['data'] ?? [])) {
            throw new ShopifyException('Shopify did not answer. Try again later.', 502);
        }
        if (! $json['data']['order']) {
            throw new ShopifyException('Shopify no longer has this order.', 404);
        }
        // Open work we may fulfil, grouped by location (one fulfilment covers one location).
        $groups = collect($json['data']['order']['fulfillmentOrders']['nodes'] ?? [])
            ->filter(fn ($fo) => in_array($fo['status'] ?? '', ['OPEN', 'IN_PROGRESS'], true)
                && collect($fo['supportedActions'] ?? [])->contains(fn ($a) => ($a['action'] ?? null) === 'CREATE_FULFILLMENT'))
            ->groupBy(fn ($fo) => $fo['assignedLocation']['location']['id'] ?? '');
        if ($groups->isEmpty()) {
            // Already shipped in Shopify, on hold, or handled by a fulfilment service.
            throw new ShopifyException('Nothing on this order can be fulfilled from here. It may be on hold, already shipped, or handled by a fulfilment app. Check it in Shopify.', 422);
        }

        $tracking = array_filter([
            'number' => trim((string) ($data['tracking_number'] ?? '')) ?: null,
            'company' => trim((string) ($data['tracking_company'] ?? '')) ?: null,
            'url' => trim((string) ($data['tracking_url'] ?? '')) ?: null,
        ]);
        foreach ($groups as $fulfilmentOrders) {
            $input = [
                'lineItemsByFulfillmentOrder' => $fulfilmentOrders->map(fn ($fo) => ['fulfillmentOrderId' => $fo['id']])->values()->all(),
                'notifyCustomer' => (bool) ($data['notify_customer'] ?? false),
            ];
            if ($tracking) {
                $input['trackingInfo'] = $tracking;
            }
            $res = $this->call($c, $token, self::FULFILLMENT_CREATE, ['fulfillment' => $input]);
            if (self::accessDenied($res)) {
                throw new ShopifyException(self::RECONNECT_FULFIL, 409);
            }
            $errors = $res['data']['fulfillmentCreate']['userErrors'] ?? [];
            if ($errors || empty($res['data']['fulfillmentCreate']['fulfillment'])) {
                $message = $errors[0]['message'] ?? ($res['errors'][0]['message'] ?? 'unknown error');
                throw new ShopifyException('Shopify did not fulfil the order: '.$message, 422);
            }
        }

        $rowTracking = $tracking ? ['number' => $tracking['number'] ?? null, 'url' => $tracking['url'] ?? null, 'company' => $tracking['company'] ?? null] : $order->tracking;
        $order->update(['fulfillment_status' => 'fulfilled', 'tracking' => $rowTracking]);
        try {
            $this->orders->notifyShipment($order->refresh(), $rowTracking);
        } catch (\Throwable $e) {
            Log::warning('[Shopify] shipping update after fulfilment failed', ['order' => $order->id, 'error' => $e->getMessage()]);
        }

        return $order->refresh();
    }

    // ─── GraphQL helpers ─────────────────────────────────────────────────────

    /** GraphQL call that turns Shopify's rate limit (HTTP 429 or a THROTTLED error) into ShopifyThrottled. */
    private function call(ShopifyConnection $c, string $token, string $query, array $variables): array
    {
        try {
            $json = $this->shopify->graphql($c->shop_domain, $token, $query, $variables);
        } catch (ShopifyException $e) {
            if ($e->upstreamStatus === 429) {
                throw new ShopifyThrottled(2);
            }
            throw $e;
        }
        $throttled = collect($json['errors'] ?? [])->contains(fn ($e) => ($e['extensions']['code'] ?? null) === 'THROTTLED');
        if ($throttled) {
            $status = $json['extensions']['cost']['throttleStatus'] ?? [];
            $needed = (float) ($json['extensions']['cost']['requestedQueryCost'] ?? 0) - (float) ($status['currentlyAvailable'] ?? 0);
            $rate = max(1.0, (float) ($status['restoreRate'] ?? 50));
            throw new ShopifyThrottled((int) max(2, min(60, ceil($needed / $rate) + 1)));
        }

        return $json;
    }

    private static function accessDenied(array $json): bool
    {
        return collect($json['errors'] ?? [])->contains(fn ($e) => ($e['extensions']['code'] ?? null) === 'ACCESS_DENIED'
            || preg_match('/access denied|not approved|protected customer data/i', (string) ($e['message'] ?? '')));
    }
}
