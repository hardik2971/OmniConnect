<?php

namespace Tests\Feature\Growth\Shopify;

use App\Models\Business;
use App\Models\DiscountCode;
use App\Models\Order;
use App\Models\ShopifyConnection;
use App\Models\ShopifyOrder;
use App\Models\WoocommerceOrder;
use App\Support\Tenant;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Growth\GrowthTestCase;

/** Past Shopify orders, fulfilment from our orders view, the all-stores orders list and Shopify discount codes. */
class ShopifyOrdersMediumTest extends GrowthTestCase
{
    private const SHOP = 'acme-store.myshopify.com';

    private const GRAPHQL = 'https://acme-store.myshopify.com/admin/api/2025-07/graphql.json';

    private const FULL_SCOPE = 'read_orders,write_orders,read_products,read_merchant_managed_fulfillment_orders,write_merchant_managed_fulfillment_orders,write_discounts';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.shopify.api_key' => 'test-client-id', 'services.shopify.api_secret' => 'shpss_test']);
        $this->answers = [];
        Http::fake(function (Request $r) {
            $next = array_shift($this->answers);
            if ($next === null || $r->url() !== self::GRAPHQL) {
                return Http::response(['errors' => [['message' => 'unexpected call']]], 500);
            }

            return is_array($next) ? Http::response($next) : $next;
        });
    }

    /** Shopify's answers, in order (an array is a 200 JSON body). */
    private array $answers = [];

    private function shopifyAnswers(mixed ...$answers): void
    {
        $this->answers = $answers;
    }

    private static function body(Request $r): array
    {
        return json_decode($r->body(), true) ?? [];
    }

    /** Act as a new workspace (the test app keeps the last signed-in user otherwise). */
    private function newTenant(array $roles = ['owner']): array
    {
        $this->app['auth']->forgetGuards();
        Tenant::set(null);

        return $this->createTenant($roles);
    }

    private function connectStore(?string $scope = self::FULL_SCOPE, ?string $businessId = null): ShopifyConnection
    {
        $conn = new ShopifyConnection(['shop_domain' => self::SHOP, 'shop_name' => 'Acme', 'access_token_encrypted' => 'shpat_x',
            'automations_exempt' => false, 'scope' => $scope, 'currency' => 'INR']);
        $conn->business_id = $businessId ?? $this->business->id;
        $conn->save();

        return $conn;
    }

    private function orderNode(int $id, string $name, array $overrides = []): array
    {
        return array_replace_recursive([
            'legacyResourceId' => (string) $id, 'name' => $name, 'createdAt' => '2026-11-20T10:00:00Z', 'cancelledAt' => null,
            'cancelReason' => null, 'note' => 'Leave at the door', 'tags' => ['vip'], 'email' => 'asha@example.com', 'phone' => '+919800000001',
            'displayFinancialStatus' => 'PAID', 'displayFulfillmentStatus' => 'UNFULFILLED', 'currencyCode' => 'INR',
            'paymentGatewayNames' => ['shopify_payments'], 'statusPageUrl' => 'https://acme-store.myshopify.com/status/'.$id,
            'totalPriceSet' => ['shopMoney' => ['amount' => '1100.00']], 'subtotalPriceSet' => ['shopMoney' => ['amount' => '1000.00']],
            'totalTaxSet' => ['shopMoney' => ['amount' => '50.00']], 'totalShippingPriceSet' => ['shopMoney' => ['amount' => '50.00']],
            'totalDiscountsSet' => ['shopMoney' => ['amount' => '0.00']],
            'customer' => ['legacyResourceId' => '77', 'firstName' => 'Asha', 'lastName' => 'Rao'],
            'billingAddress' => ['firstName' => 'Asha', 'lastName' => 'Rao', 'name' => 'Asha Rao', 'city' => 'Pune', 'countryCodeV2' => 'IN'],
            'shippingAddress' => ['firstName' => 'Asha', 'lastName' => 'Rao', 'name' => 'Asha Rao', 'address1' => '1 MG Road', 'city' => 'Pune', 'countryCodeV2' => 'IN'],
            'lineItems' => ['nodes' => [['title' => 'Tee', 'quantity' => 2, 'sku' => 'TEE-1', 'variantTitle' => 'M',
                'originalUnitPriceSet' => ['shopMoney' => ['amount' => '500.00']], 'image' => ['url' => 'https://cdn.example/tee.png']]]],
            'fulfillments' => [],
        ], $overrides);
    }

    private function ordersPage(array $nodes, ?string $next = null): array
    {
        return ['data' => ['orders' => ['pageInfo' => ['hasNextPage' => $next !== null, 'endCursor' => $next], 'nodes' => $nodes]]];
    }

    // ─── Import ──────────────────────────────────────────────────────────────

    public function test_sync_imports_past_orders_page_by_page_without_sending_messages(): void
    {
        $this->createTenant();
        $this->connectStore();
        $this->shopifyAnswers($this->ordersPage([$this->orderNode(1001, '#1001')], 'cursor-1'),
            $this->ordersPage([$this->orderNode(1002, '#1002', ['displayFulfillmentStatus' => 'PARTIALLY_FULFILLED'])]));

        $this->postJson('/api/v1/connectors/shopify/orders/sync', [], $this->authHeaders())->assertOk();

        $orders = $this->inTenant(fn () => ShopifyOrder::query()->orderBy('shopify_order_id')->get());
        $this->assertCount(2, $orders);
        $first = $orders[0];
        $this->assertSame('#1001', $first->order_number);
        $this->assertSame('paid', $first->financial_status);
        $this->assertNull($first->fulfillment_status);
        $this->assertSame('partial', $orders[1]->fulfillment_status);
        $this->assertSame('2026-11-20 10:00:00', $first->ordered_at->utc()->format('Y-m-d H:i:s'));
        $this->assertSame('Asha Rao', $first->customer_name);
        $this->assertSame('1 MG Road', $first->details['shipping_address']['address1']);
        $this->assertSame('50.00', $first->details['total_tax']);
        $this->assertSame('TEE-1', $first->line_items[0]['sku']);
        $this->assertSame([], self::$sent, 'An import must never message customers.');

        // The second page asked for the cursor of the first.
        Http::assertSent(fn (Request $r) => (self::body($r)['variables']['after'] ?? null) === 'cursor-1');

        $this->getJson('/api/v1/connectors/shopify/orders/sync', $this->authHeaders())->assertOk()
            ->assertJsonPath('data.syncing', false)->assertJsonPath('data.status', 'idle')
            ->assertJsonPath('data.imported_count', 2)->assertJsonPath('data.history_days', 60)
            ->assertJsonPath('data.needs_permission', false);

        // Running it again updates instead of duplicating.
        $this->shopifyAnswers($this->ordersPage([$this->orderNode(1001, '#1001', ['displayFinancialStatus' => 'REFUNDED'])]));
        $this->postJson('/api/v1/connectors/shopify/orders/sync', [], $this->authHeaders())->assertOk();
        $this->assertSame(2, $this->inTenant(fn () => ShopifyOrder::count()));
        $this->assertSame('refunded', $this->inTenant(fn () => ShopifyOrder::where('shopify_order_id', '1001')->value('financial_status')));
    }

    public function test_sync_waits_and_retries_when_shopify_rate_limits(): void
    {
        $this->createTenant();
        $this->connectStore();
        $this->shopifyAnswers(
            ['errors' => [['message' => 'Throttled', 'extensions' => ['code' => 'THROTTLED']]],
                'extensions' => ['cost' => ['requestedQueryCost' => 500, 'throttleStatus' => ['currentlyAvailable' => 100, 'restoreRate' => 100]]]],
            Http::response('Too many requests', 429),
            $this->ordersPage([$this->orderNode(1001, '#1001')]));

        $this->postJson('/api/v1/connectors/shopify/orders/sync', [], $this->authHeaders())->assertOk();

        $this->assertSame(1, $this->inTenant(fn () => ShopifyOrder::count()));
        Http::assertSentCount(3);
        $this->getJson('/api/v1/connectors/shopify/orders/sync', $this->authHeaders())->assertJsonPath('data.status', 'idle');
    }

    public function test_sync_falls_back_without_customer_fields_when_not_approved(): void
    {
        $this->createTenant();
        $this->connectStore();
        $this->shopifyAnswers(['errors' => [['message' => 'This app is not approved to access the Customer object.', 'extensions' => ['code' => 'ACCESS_DENIED']]]],
            $this->ordersPage([$this->orderNode(1001, '#1001', ['email' => null, 'phone' => null, 'customer' => null, 'billingAddress' => null, 'shippingAddress' => null])]));

        $this->postJson('/api/v1/connectors/shopify/orders/sync', [], $this->authHeaders())->assertOk();

        $this->assertSame(1, $this->inTenant(fn () => ShopifyOrder::count()));
        Http::assertSent(fn (Request $r) => ! str_contains(self::body($r)['query'], 'shippingAddress'));
    }

    public function test_sync_needs_permission_and_automation_manager(): void
    {
        $this->createTenant();
        $this->connectStore('read_products');

        $this->getJson('/api/v1/connectors/shopify/orders/sync', $this->authHeaders())->assertOk()->assertJsonPath('data.needs_permission', true);
        $this->postJson('/api/v1/connectors/shopify/orders/sync', [], $this->authHeaders())->assertStatus(409)
            ->assertJsonPath('message', 'Reconnect your store once and allow reading orders to copy past orders.');
        $this->getJson('/api/v1/connectors/shopify/status', $this->authHeaders())
            ->assertJsonPath('data.permissions.import_orders', false)->assertJsonPath('data.permissions.fulfil_orders', false)
            ->assertJsonPath('data.permissions.discounts', false);

        [, , $operatorToken] = $this->newTenant(['operator']);
        $this->connectStore();
        $this->postJson('/api/v1/connectors/shopify/orders/sync', [], $this->authHeaders($operatorToken))->assertForbidden();
        Http::assertNothingSent();
    }

    // ─── Detail + fulfil ─────────────────────────────────────────────────────

    private function storedOrder(array $attrs = []): ShopifyOrder
    {
        return $this->inTenant(fn () => ShopifyOrder::create(array_merge([
            'shop_domain' => self::SHOP, 'shopify_order_id' => '1001', 'order_number' => '#1001', 'customer_name' => 'Asha Rao',
            'currency' => 'INR', 'total_price' => 1100, 'financial_status' => 'paid', 'fulfillment_status' => null,
            'line_items' => [['title' => 'Tee', 'quantity' => 2, 'price' => '500.00']],
            'details' => ['subtotal_price' => '1000.00', 'shipping_address' => ['city' => 'Pune']], 'ordered_at' => now()->subDay(),
        ], $attrs)));
    }

    public function test_order_detail_shows_items_totals_and_fulfil_state(): void
    {
        $this->createTenant();
        $this->connectStore('read_orders');
        $order = $this->storedOrder();

        $this->getJson("/api/v1/connectors/shopify/orders/{$order->id}", $this->authHeaders())->assertOk()
            ->assertJsonPath('data.order_number', '#1001')
            ->assertJsonPath('data.details.shipping_address.city', 'Pune')
            ->assertJsonPath('data.line_items.0.title', 'Tee')
            ->assertJsonPath('data.can_fulfil', true)
            ->assertJsonPath('data.fulfil_needs_permission', true)
            ->assertJsonPath('data.admin_url', 'https://acme-store.myshopify.com/admin/orders/1001');
    }

    public function test_fulfil_creates_a_fulfilment_per_location_with_tracking(): void
    {
        $this->createTenant();
        $this->connectStore();
        $order = $this->storedOrder();
        $this->shopifyAnswers(
            ['data' => ['order' => ['id' => 'gid://shopify/Order/1001', 'displayFulfillmentStatus' => 'UNFULFILLED', 'fulfillmentOrders' => ['nodes' => [
                ['id' => 'gid://shopify/FulfillmentOrder/1', 'status' => 'OPEN', 'assignedLocation' => ['location' => ['id' => 'L1']], 'supportedActions' => [['action' => 'CREATE_FULFILLMENT']]],
                ['id' => 'gid://shopify/FulfillmentOrder/2', 'status' => 'CLOSED', 'assignedLocation' => ['location' => ['id' => 'L1']], 'supportedActions' => []],
                ['id' => 'gid://shopify/FulfillmentOrder/3', 'status' => 'OPEN', 'assignedLocation' => ['location' => ['id' => 'L2']], 'supportedActions' => [['action' => 'CREATE_FULFILLMENT']]],
            ]]]]],
            ['data' => ['fulfillmentCreate' => ['fulfillment' => ['id' => 'gid://shopify/Fulfillment/9', 'status' => 'SUCCESS'], 'userErrors' => []]]],
            ['data' => ['fulfillmentCreate' => ['fulfillment' => ['id' => 'gid://shopify/Fulfillment/10', 'status' => 'SUCCESS'], 'userErrors' => []]]]);

        $this->postJson("/api/v1/connectors/shopify/orders/{$order->id}/fulfil", [
            'tracking_number' => 'CP123', 'tracking_company' => 'Courier', 'tracking_url' => 'https://track.example/CP123', 'notify_customer' => true,
        ], $this->authHeaders())->assertOk()
            ->assertJsonPath('data.fulfillment_status', 'fulfilled')
            ->assertJsonPath('data.tracking.number', 'CP123')
            ->assertJsonPath('data.can_fulfil', false);

        Http::assertSentCount(3);
        Http::assertSent(function (Request $r) {
            $f = self::body($r)['variables']['fulfillment'] ?? null;

            return $f && $f['lineItemsByFulfillmentOrder'] === [['fulfillmentOrderId' => 'gid://shopify/FulfillmentOrder/1']]
                && $f['notifyCustomer'] === true && $f['trackingInfo'] === ['number' => 'CP123', 'company' => 'Courier', 'url' => 'https://track.example/CP123'];
        });
        Http::assertSent(fn (Request $r) => (self::body($r)['variables']['fulfillment']['lineItemsByFulfillmentOrder'][0]['fulfillmentOrderId'] ?? null) === 'gid://shopify/FulfillmentOrder/3');

        // Already fulfilled: refused without calling Shopify.
        $this->postJson("/api/v1/connectors/shopify/orders/{$order->id}/fulfil", [], $this->authHeaders())->assertStatus(422);
        Http::assertSentCount(3);
    }

    public function test_fulfil_reports_shopify_user_errors_and_nothing_open(): void
    {
        $this->createTenant();
        $this->connectStore();
        $order = $this->storedOrder();
        $fos = ['data' => ['order' => ['id' => 'x', 'fulfillmentOrders' => ['nodes' => [
            ['id' => 'gid://shopify/FulfillmentOrder/1', 'status' => 'OPEN', 'assignedLocation' => ['location' => ['id' => 'L1']], 'supportedActions' => [['action' => 'CREATE_FULFILLMENT']]],
        ]]]]];
        $this->shopifyAnswers($fos,
            ['data' => ['fulfillmentCreate' => ['fulfillment' => null, 'userErrors' => [['field' => ['fulfillment'], 'message' => 'Fulfillment order is on hold']]]]],
            ['data' => ['order' => ['id' => 'x', 'fulfillmentOrders' => ['nodes' => [['id' => 'a', 'status' => 'ON_HOLD', 'supportedActions' => []]]]]]]);

        $this->postJson("/api/v1/connectors/shopify/orders/{$order->id}/fulfil", [], $this->authHeaders())->assertStatus(422)
            ->assertJsonPath('message', 'Shopify did not fulfil the order: Fulfillment order is on hold');
        $this->postJson("/api/v1/connectors/shopify/orders/{$order->id}/fulfil", [], $this->authHeaders())->assertStatus(422);
        $this->assertNull($order->refresh()->fulfillment_status);
    }

    public function test_fulfil_needs_permission_role_and_own_tenant(): void
    {
        [, $first] = $this->createTenant();
        $this->connectStore('read_orders,write_orders');
        $order = $this->storedOrder();

        $this->postJson("/api/v1/connectors/shopify/orders/{$order->id}/fulfil", [], $this->authHeaders())->assertStatus(409)
            ->assertJsonPath('message', 'Reconnect your store once and allow managing fulfilments to mark orders as fulfilled from here.');
        $this->postJson("/api/v1/connectors/shopify/orders/{$order->id}/fulfil", ['tracking_url' => 'not a url'], $this->authHeaders())->assertStatus(422);

        // Another workspace can neither see nor fulfil it.
        $this->newTenant();
        $this->connectStore();
        $this->getJson("/api/v1/connectors/shopify/orders/{$order->id}", $this->authHeaders())->assertNotFound();
        $this->postJson("/api/v1/connectors/shopify/orders/{$order->id}/fulfil", [], $this->authHeaders())->assertNotFound();

        // An agent without commerce access cannot fulfil.
        [, , $operatorToken] = $this->newTenant(['operator']);
        $this->postJson("/api/v1/connectors/shopify/orders/{$order->id}/fulfil", [], $this->authHeaders($operatorToken))->assertForbidden();
        Http::assertNothingSent();
        $this->assertInstanceOf(Business::class, $first);
    }

    // ─── One orders list ─────────────────────────────────────────────────────

    private function seedAllSources(): void
    {
        $this->inTenant(function () {
            Order::create(['contact_name' => 'Ravi Own', 'contact_phone' => '919811111111', 'total_amount' => 250, 'currency' => 'INR',
                'status' => 'pending', 'payment_status' => 'unpaid', 'ordered_at' => now()->subDays(3)]);
            WoocommerceOrder::create(['external_id' => 'shop.example#55', 'order_number' => '55', 'customer_name' => 'Wendy Woo',
                'email' => 'wendy@example.com', 'currency' => 'INR', 'total_price' => 900, 'status' => 'completed', 'line_items' => [['name' => 'Mug', 'quantity' => 1]],
                'ordered_at' => now()->subDays(1)]);
        });
        $this->storedOrder(['ordered_at' => now()->subDays(2)]);
    }

    public function test_all_orders_lists_every_store_with_filters_search_dates_and_paging(): void
    {
        $this->createTenant();
        $this->connectStore('read_orders'); // can_fulfil needs the order's store to be the connected one
        $this->seedAllSources();
        $h = $this->authHeaders();

        $res = $this->getJson('/api/v1/orders/all', $h)->assertOk()->assertJsonPath('pagination.total', 3);
        $this->assertSame(['woocommerce', 'shopify', 'own'], array_column($res->json('data'), 'source'), 'Newest first.');
        $res->assertJsonPath('data.0.number', '#55')->assertJsonPath('data.0.payment_status', 'paid')
            ->assertJsonPath('data.0.fulfillment_status', 'fulfilled')->assertJsonPath('data.0.status', 'completed')
            ->assertJsonPath('data.0.item_count', 1)
            ->assertJsonPath('data.1.number', '#1001')->assertJsonPath('data.1.can_fulfil', true)->assertJsonPath('data.1.total', 1100)
            ->assertJsonPath('data.2.payment_status', 'pending')->assertJsonPath('data.2.status', 'open')->assertJsonPath('data.2.channel', 'whatsapp');

        $this->getJson('/api/v1/orders/all?source=shopify', $h)->assertJsonPath('pagination.total', 1)->assertJsonPath('data.0.source', 'shopify');
        $this->getJson('/api/v1/orders/all?payment_status=pending', $h)->assertJsonPath('pagination.total', 1)->assertJsonPath('data.0.source', 'own');
        $this->getJson('/api/v1/orders/all?fulfillment_status=unfulfilled', $h)->assertJsonPath('pagination.total', 2);
        $this->getJson('/api/v1/orders/all?status=completed', $h)->assertJsonPath('pagination.total', 1);
        $this->getJson('/api/v1/orders/all?search=wendy@', $h)->assertJsonPath('pagination.total', 1)->assertJsonPath('data.0.source', 'woocommerce');
        $this->getJson('/api/v1/orders/all?search=%231001', $h)->assertJsonPath('pagination.total', 1)->assertJsonPath('data.0.source', 'shopify');
        $ownRef = $this->getJson('/api/v1/orders/all?source=own', $h)->json('data.0.number');
        $this->getJson('/api/v1/orders/all?search='.urlencode($ownRef), $h)->assertJsonPath('pagination.total', 1)->assertJsonPath('data.0.source', 'own');
        $this->getJson('/api/v1/orders/all?from_date='.now()->subDays(2)->toDateString(), $h)->assertJsonPath('pagination.total', 2);
        $this->getJson('/api/v1/orders/all?to_date='.now()->subDays(3)->toDateString(), $h)->assertJsonPath('pagination.total', 1);

        $paged = $this->getJson('/api/v1/orders/all?per_page=2&page=2', $h)->assertOk();
        $paged->assertJsonPath('pagination.total', 3)->assertJsonPath('pagination.total_pages', 2)->assertJsonPath('data.0.source', 'own');

        $this->getJson('/api/v1/orders/all?source=amazon', $h)->assertStatus(422);
        $this->getJson('/api/v1/orders/all?payment_status=maybe', $h)->assertStatus(422);
    }

    public function test_all_orders_never_shows_another_workspace(): void
    {
        $this->createTenant();
        $this->seedAllSources();

        $this->newTenant();
        $this->getJson('/api/v1/orders/all', $this->authHeaders())->assertOk()->assertJsonPath('pagination.total', 0);
        // The per-store pages still work as before.
        $this->getJson('/api/v1/connectors/shopify/orders', $this->authHeaders())->assertOk()->assertJsonPath('pagination.total', 0);
    }

    // ─── Discount codes in Shopify ───────────────────────────────────────────

    public function test_discount_codes_are_copied_to_shopify_switched_and_deleted(): void
    {
        $this->createTenant();
        $this->connectStore();
        $this->shopifyAnswers(['data' => ['discountCodeBasicCreate' => ['codeDiscountNode' => ['id' => 'gid://shopify/DiscountCodeNode/42'], 'userErrors' => []]]],
            ['data' => ['discountCodeDeactivate' => ['codeDiscountNode' => ['id' => 'gid://shopify/DiscountCodeNode/42'], 'userErrors' => []]]],
            ['data' => ['discountCodeDelete' => ['deletedCodeDiscountId' => 'gid://shopify/DiscountCodeNode/42', 'userErrors' => []]]]);
        $h = $this->authHeaders();

        $id = $this->postJson('/api/v1/discount-codes', ['type' => 'percent', 'value' => 15, 'code' => 'SAVE15', 'valid_days' => 7, 'min_order_amount' => 500, 'max_uses' => 100], $h)
            ->assertCreated()->assertJsonPath('data.shopify_discount_id', 'gid://shopify/DiscountCodeNode/42')->assertJsonPath('data.shopify_error', null)
            ->json('data.id');
        Http::assertSent(function (Request $r) {
            $in = self::body($r)['variables']['basicCodeDiscount'] ?? null;

            return $in && $in['code'] === 'SAVE15' && $in['customerGets']['value'] === ['percentage' => 0.15]
                && $in['customerGets']['items'] === ['all' => true] && $in['context'] === ['all' => 'ALL']
                && $in['minimumRequirement']['subtotal']['greaterThanOrEqualToSubtotal'] === '500.00'
                && $in['usageLimit'] === 100 && $in['appliesOncePerCustomer'] === true && $in['endsAt'] !== null;
        });

        $this->patchJson("/api/v1/discount-codes/{$id}", ['is_active' => false], $h)->assertOk();
        Http::assertSent(fn (Request $r) => str_contains(self::body($r)['query'], 'discountCodeDeactivate'));

        $this->deleteJson("/api/v1/discount-codes/{$id}", [], $h)->assertOk();
        Http::assertSent(fn (Request $r) => str_contains(self::body($r)['query'], 'discountCodeDelete') && self::body($r)['variables']['id'] === 'gid://shopify/DiscountCodeNode/42');
        $this->assertSame(0, $this->inTenant(fn () => DiscountCode::count()));
    }

    public function test_discount_code_shows_why_it_is_not_in_shopify(): void
    {
        $this->createTenant();
        $this->connectStore('read_orders');
        $h = $this->authHeaders();

        $this->postJson('/api/v1/discount-codes', ['type' => 'percent', 'value' => 10], $h)->assertCreated()
            ->assertJsonPath('data.shopify_discount_id', null)
            ->assertJsonPath('data.shopify_error', 'Reconnect your Shopify store once and allow managing discounts to copy codes there.');

        ShopifyConnection::withoutGlobalScopes()->update(['scope' => self::FULL_SCOPE]);
        $this->postJson('/api/v1/discount-codes', ['type' => 'fixed', 'value' => 5, 'currency' => 'USD'], $h)->assertCreated()
            ->assertJsonPath('data.shopify_error', 'Your Shopify store sells in INR, so this USD code is not copied there.');
        Http::assertNothingSent();

        // A refused create keeps the code here and says why.
        $this->shopifyAnswers(['data' => ['discountCodeBasicCreate' => ['codeDiscountNode' => null, 'userErrors' => [['field' => ['code'], 'message' => 'Code must be unique.']]]]]);
        $this->postJson('/api/v1/discount-codes', ['type' => 'percent', 'value' => 20, 'code' => 'TAKEN'], $h)->assertCreated()
            ->assertJsonPath('data.shopify_error', 'Not in your Shopify store: Code must be unique.');

        // Without a store nothing is sent at all.
        $this->newTenant();
        $before = count(Http::recorded());
        $this->postJson('/api/v1/discount-codes', ['type' => 'percent', 'value' => 10], $this->authHeaders())->assertCreated()->assertJsonPath('data.shopify_error', null);
        $this->assertCount($before, Http::recorded());
    }

    public function test_disconnect_forgets_the_store_discount_ids(): void
    {
        $this->createTenant();
        $this->connectStore();
        $code = $this->inTenant(fn () => DiscountCode::create(['code' => 'KEEP10', 'type' => 'percent', 'value' => 10, 'shopify_discount_id' => 'gid://shopify/DiscountCodeNode/1']));

        $this->postJson('/api/v1/connectors/shopify/disconnect', [], $this->authHeaders())->assertOk();

        $this->assertNull($code->refresh()->shopify_discount_id);
    }
}
