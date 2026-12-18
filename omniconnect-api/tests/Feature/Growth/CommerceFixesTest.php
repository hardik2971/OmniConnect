<?php

namespace Tests\Feature\Growth;

use App\Models\BusinessUser;
use App\Models\ChannelConnection;
use App\Models\DiscountCode;
use App\Models\ShopifyConnection;
use App\Models\ShopifyOrder;
use App\Models\User;
use App\Models\WoocommerceConnection;
use App\Services\Shopify\ShopifyOrderService;
use App\Services\Shopify\ShopifyWebhookService;
use App\Support\SafeUrlFetcher;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/** Fixes from the recheck: Shopify order import, all-orders fulfil flag, discount deletes and the role gates of commerce pickers. */
class CommerceFixesTest extends GrowthTestCase
{
    private const SHOP = 'acme-store.myshopify.com';

    /** Shopify GraphQL answers, in order. */
    private array $shopify = [];

    /** WooCommerce status to answer with. */
    private int $wooStatus = 200;

    private array $wooCalls = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.shopify.api_key' => 'test-client-id', 'services.shopify.api_secret' => 'shpss_test']);
        $this->app->bind(SafeUrlFetcher::class, fn () => new class extends SafeUrlFetcher
        {
            protected function resolve(string $host): array
            {
                return ['93.184.216.34'];
            }
        });
        Http::fake(function (Request $r) {
            if (str_contains($r->url(), 'myshopify.com')) {
                return Http::response(array_shift($this->shopify) ?? ['errors' => [['message' => 'unexpected call']]]);
            }
            if (str_contains($r->url(), 'shop.test')) {
                $this->wooCalls[] = [$r->method(), parse_url($r->url(), PHP_URL_PATH)];

                return Http::response($this->wooStatus === 200 ? ['id' => 99] : ['code' => 'x'], $this->wooStatus);
            }

            return Http::response([], 500);
        });
    }

    private function connectStore(): ShopifyConnection
    {
        $conn = new ShopifyConnection(['shop_domain' => self::SHOP, 'shop_name' => 'Acme', 'access_token_encrypted' => 'shpat_x',
            'automations_exempt' => false, 'scope' => 'read_orders,write_orders,write_discounts', 'currency' => 'INR']);
        $conn->business_id = $this->business->id;
        $conn->save();

        return $conn;
    }

    private function member(array $roles): string
    {
        $user = User::create(['name' => 'Member', 'email' => uniqid('m').'@example.com', 'password' => 'Password123', 'is_email_verified' => true]);
        BusinessUser::create(['business_id' => $this->business->id, 'user_id' => $user->id, 'roles' => $roles, 'accepted_at' => now()]);
        $t = $user->createToken('t');
        $t->accessToken->forceFill(['business_id' => $this->business->id])->save();
        $this->app['auth']->forgetGuards();

        return $t->plainTextToken;
    }

    // ─── Shopify import ──────────────────────────────────────────────────────

    public function test_importing_an_order_keeps_the_checkout_token_a_webhook_stored(): void
    {
        $this->createTenant();
        $hooks = app(ShopifyWebhookService::class);
        $this->inTenant(fn () => $hooks->upsertOrder(self::SHOP, ['id' => 1001, 'name' => '#1001', 'checkout_token' => 'tok-1', 'financial_status' => 'pending',
            'total_price' => '100.00', 'currency' => 'INR', 'line_items' => [['title' => 'Tee', 'quantity' => 1, 'price' => '100.00']]]));

        // The import (GraphQL) has no checkout token.
        $imported = ShopifyOrderService::toRestShape(['legacyResourceId' => '1001', 'name' => '#1001', 'displayFinancialStatus' => 'PAID',
            'displayFulfillmentStatus' => 'UNFULFILLED', 'currencyCode' => 'INR', 'totalPriceSet' => ['shopMoney' => ['amount' => '100.00']]]);
        $this->assertArrayNotHasKey('checkout_token', $imported);
        $this->inTenant(fn () => $hooks->upsertOrder(self::SHOP, $imported));

        $order = $this->inTenant(fn () => ShopifyOrder::where('shopify_order_id', '1001')->firstOrFail());
        $this->assertSame('tok-1', $order->checkout_token, 'The import must not wipe the checkout token.');
        $this->assertSame('paid', $order->financial_status, 'Fields the import carries are still updated.');

        // A webhook that does carry it still replaces it.
        $this->inTenant(fn () => $hooks->upsertOrder(self::SHOP, ['id' => 1001, 'checkout_token' => null]));
        $this->assertNull($order->refresh()->checkout_token);
        $this->assertSame('paid', $order->financial_status);
    }

    public function test_imported_fulfilment_states_use_the_webhook_values(): void
    {
        $state = fn (string $s) => ShopifyOrderService::toRestShape(['legacyResourceId' => '1', 'displayFulfillmentStatus' => $s])['fulfillment_status'];

        $this->assertSame('fulfilled', $state('FULFILLED'));
        $this->assertSame('partial', $state('PARTIALLY_FULFILLED'));
        $this->assertSame('restocked', $state('RESTOCKED'));
        foreach (['UNFULFILLED', 'IN_PROGRESS', 'ON_HOLD', 'OPEN', 'PENDING_FULFILLMENT', 'SCHEDULED', 'REQUEST_DECLINED', ''] as $s) {
            $this->assertNull($state($s), "$s is not shipped yet, as the webhooks send it.");
        }
    }

    // ─── All orders ──────────────────────────────────────────────────────────

    public function test_all_orders_can_fulfil_only_orders_of_the_connected_store(): void
    {
        $this->createTenant();
        $make = fn (string $id, string $shop, int $daysAgo) => $this->inTenant(fn () => ShopifyOrder::create(['shop_domain' => $shop, 'shopify_order_id' => $id,
            'order_number' => '#'.$id, 'currency' => 'INR', 'total_price' => 100, 'financial_status' => 'paid', 'line_items' => [], 'ordered_at' => now()->subDays($daysAgo)]));
        $make('1', self::SHOP, 1);
        $make('2', 'old-store.myshopify.com', 2);

        // No store connected: nothing can be fulfilled.
        $this->getJson('/api/v1/orders/all?source=shopify', $this->authHeaders())->assertOk()
            ->assertJsonPath('data.0.can_fulfil', false)->assertJsonPath('data.1.can_fulfil', false);

        $this->connectStore();
        $this->getJson('/api/v1/orders/all?source=shopify', $this->authHeaders())->assertOk()
            ->assertJsonPath('data.0.number', '#1')->assertJsonPath('data.0.can_fulfil', true)
            ->assertJsonPath('data.1.number', '#2')->assertJsonPath('data.1.can_fulfil', false);
    }

    // ─── Discount codes ──────────────────────────────────────────────────────

    public function test_automation_managers_manage_discount_codes(): void
    {
        $this->createTenant();
        $token = $this->member(['automation_manager']);

        $id = $this->postJson('/api/v1/discount-codes', ['type' => 'percent', 'value' => 10, 'code' => 'AM10'], $this->authHeaders($token))->assertCreated()->json('data.id');
        $this->patchJson("/api/v1/discount-codes/$id", ['is_active' => false], $this->authHeaders($token))->assertOk();
        $this->deleteJson("/api/v1/discount-codes/$id", [], $this->authHeaders($token))->assertOk();

        $this->postJson('/api/v1/discount-codes', ['type' => 'percent', 'value' => 10], $this->authHeaders($this->member(['dashboard_viewer'])))->assertForbidden();
    }

    private function codeInBothStores(): DiscountCode
    {
        $this->connectStore();
        $this->inTenant(function () {
            $woo = new WoocommerceConnection(['store_url' => 'https://shop.test', 'consumer_key_encrypted' => 'ck_x', 'consumer_secret_encrypted' => 'cs_x', 'webhook_secret_encrypted' => 'w']);
            $woo->business_id = $this->business->id;
            $woo->save();
        });

        return $this->inTenant(fn () => DiscountCode::create(['code' => 'BOTH10', 'type' => 'percent', 'value' => 10,
            'shopify_discount_id' => 'gid://shopify/DiscountCodeNode/1', 'woocommerce_coupon_id' => '55']));
    }

    public function test_a_code_shopify_refuses_to_delete_stays_everywhere(): void
    {
        $this->createTenant();
        $code = $this->codeInBothStores();
        $this->shopify = [['data' => ['discountCodeDelete' => null], 'errors' => [['message' => 'Throttled']]]];

        $this->deleteJson("/api/v1/discount-codes/{$code->id}", [], $this->authHeaders())->assertStatus(409);

        $this->assertSame([], $this->wooCalls, 'WooCommerce must keep its coupon while the code stays here.');
        $code->refresh();
        $this->assertSame('55', (string) $code->woocommerce_coupon_id);
        $this->assertSame('gid://shopify/DiscountCodeNode/1', $code->shopify_discount_id);
    }

    public function test_a_code_woocommerce_refuses_to_delete_forgets_the_shopify_copy_it_dropped(): void
    {
        $this->createTenant();
        $code = $this->codeInBothStores();
        $this->shopify = [['data' => ['discountCodeDelete' => ['deletedCodeDiscountId' => 'gid://shopify/DiscountCodeNode/1', 'userErrors' => []]]]];
        $this->wooStatus = 500;

        $this->deleteJson("/api/v1/discount-codes/{$code->id}", [], $this->authHeaders())->assertStatus(409);

        $code->refresh();
        $this->assertNull($code->shopify_discount_id, 'Shopify dropped it, so we no longer point at it.');
        $this->assertSame('55', (string) $code->woocommerce_coupon_id);

        // Trying again only asks WooCommerce.
        $this->wooStatus = 200;
        $this->deleteJson("/api/v1/discount-codes/{$code->id}", [], $this->authHeaders())->assertOk();
        $this->assertSame(0, $this->inTenant(fn () => DiscountCode::count()));
    }

    // ─── Pickers other pages need ────────────────────────────────────────────

    public function test_automation_managers_read_pipelines_for_the_chatbot_deal_step(): void
    {
        $this->createTenant();
        $token = $this->member(['automation_manager']);

        $this->getJson('/api/v1/pipelines', $this->authHeaders($token))->assertOk()->assertJsonPath('data.0.is_default', true);
        $this->postJson('/api/v1/pipelines', ['name' => 'Sales'], $this->authHeaders($token))->assertForbidden();
        $id = $this->getJson('/api/v1/pipelines', $this->authHeaders($token))->json('data.0.id');
        $this->getJson("/api/v1/pipelines/$id/board", $this->authHeaders($token))->assertForbidden();
        $this->getJson('/api/v1/deals', $this->authHeaders($token))->assertForbidden();
    }

    public function test_template_and_broadcast_managers_list_mailboxes_for_a_test_email(): void
    {
        $this->createTenant();
        $this->inTenant(function () {
            ChannelConnection::create(['type' => 'email', 'name' => 'Support mail', 'external_id' => 'help@example.com', 'status' => 'connected',
                'credentials' => ['email' => 'help@example.com', 'password' => 'secret']]);
            ChannelConnection::create(['type' => 'email', 'name' => 'Old mail', 'external_id' => 'old@example.com', 'status' => 'disconnected', 'credentials' => []]);
            ChannelConnection::create(['type' => 'sms', 'name' => 'Shop SMS', 'external_id' => '+15550001111', 'status' => 'connected', 'credentials' => []]);
        });

        foreach (['template_manager', 'broadcast_manager'] as $role) {
            $res = $this->getJson('/api/v1/email-templates/mailboxes', $this->authHeaders($this->member([$role])))->assertOk();
            $this->assertSame(['Support mail'], array_column($res->json('data'), 'name'), $role);
            $this->assertSame(['id', 'name', 'is_enabled'], array_keys($res->json('data.0')), 'Names only, never the credentials.');
        }
        $this->getJson('/api/v1/email-templates/mailboxes', $this->authHeaders($this->member(['operator'])))->assertForbidden();
    }
}
