<?php

namespace Tests\Feature\Growth\Commerce;

use App\Models\Conversation;
use App\Models\CreemPaymentRequest;
use App\Models\Order;
use App\Models\Product;
use App\Models\ShopifyConnection;
use App\Models\ShopifyOrder;
use App\Services\WhatsApp\WhatsAppCloudService;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Growth\GrowthTestCase;

/**
 * Commerce screens, driven with the exact bodies omniconnect-front sends
 * (src/api/commerce.api.ts and src/components/commerce/*).
 */
class CommerceFrontContractTest extends GrowthTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->createTenant(['owner'], ['trial_ends_at' => now()->addDays(7)]);
    }

    private function openConversation(string $waId = '919800000001'): Conversation
    {
        $inbound = $this->makeInbound($this->makeContact($waId), 'hi');

        return Conversation::withoutGlobalScopes()->find($inbound->conversation_id);
    }

    /** Body built by ResourceFormDialog for catalog-view productFields ("" → null). */
    private function productBody(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Cotton Kurta', 'price' => 1299, 'sale_price' => 999, 'currency' => null, 'stock' => 50,
            'sku' => 'KUR-1', 'retailer_id' => null, 'image_url' => 'https://cdn.example.test/kurta.jpg',
            'description' => 'Hand block printed', 'is_active' => true,
        ], $overrides);
    }

    // ─── Bug 1: order automations ────────────────────────────────────────────

    public function test_order_automations_toggle_templates_and_custom_mapping(): void
    {
        $h = $this->authHeaders();

        $this->getJson('/api/v1/order-automations/settings', $h)->assertOk()->assertJsonPath('data.order_placed_enabled', true);
        // Each switch saves on its own: {[settingKey]: bool}.
        $this->putJson('/api/v1/order-automations/settings', ['order_cancelled_enabled' => true], $h)
            ->assertOk()->assertJsonPath('data.order_cancelled_enabled', true)->assertJsonPath('data.order_placed_enabled', true);
        $this->putJson('/api/v1/order-automations/settings', ['order_cancelled_enabled' => false], $h)
            ->assertOk()->assertJsonPath('data.order_cancelled_enabled', false);

        // The front unwraps data.templates (an array) — the old screen called .some() on the envelope object.
        $templates = $this->getJson('/api/v1/order-automations/templates', $h)->assertOk()->json('data.templates');
        $this->assertIsArray($templates);
        $this->assertTrue(array_is_list($templates));
        $this->assertNotEmpty($templates);
        $this->assertArrayHasKey('status', $templates[0]);

        $this->makeTemplate('my_order_ack', ['category' => 'UTILITY', 'components' => [['type' => 'BODY', 'text' => 'Hi {{1}}, order {{2}} received']]]);
        // AutomationTemplatesCard save: one row per event.
        $res = $this->putJson('/api/v1/order-automations/automation-templates', ['templates' => [
            ['event_key' => 'order_placed', 'mode' => 'custom', 'template_name' => 'my_order_ack', 'variable_mapping' => ['1' => 'customer_name', '2' => 'order_number']],
            ['event_key' => 'order_processing', 'mode' => 'default', 'template_name' => null, 'variable_mapping' => []],
        ]], $h)->assertOk();
        $rows = collect($res->json('data.templates'))->keyBy('event_key');
        $this->assertSame('custom', $rows['order_placed']['mode']);
        $this->assertSame(['1' => 'customer_name', '2' => 'order_number'], $rows['order_placed']['variable_mapping']);
        $this->assertSame('default', $rows['order_processing']['mode']);

        $get = collect($this->getJson('/api/v1/order-automations/automation-templates', $h)->assertOk()->json('data.templates'))->keyBy('event_key');
        $this->assertSame('my_order_ack', $get['order_placed']['template_name']);
    }

    // ─── Bug 2: products ─────────────────────────────────────────────────────

    public function test_new_product_saves_sale_price_stock_and_defaults_currency_to_store_currency(): void
    {
        $h = $this->authHeaders();
        $id = $this->postJson('/api/v1/products', $this->productBody(), $h)->assertCreated()
            ->assertJsonPath('data.currency', 'INR')
            ->assertJsonPath('data.sale_price', '999.00')
            ->assertJsonPath('data.stock', 50)
            ->assertJsonPath('data.is_active', true)
            ->assertJsonPath('data.availability', 'in_stock')
            ->json('data.id');

        $row = $this->inTenant(fn () => Product::find($id));
        $this->assertSame('999.00', (string) $row->sale_price);
        $this->assertSame(50, $row->stock);

        // Edit: stock 0 → out of stock; explicit currency kept.
        $this->patchJson("/api/v1/products/{$id}", $this->productBody(['stock' => 0, 'currency' => 'USD']), $h)->assertOk()
            ->assertJsonPath('data.stock', 0)->assertJsonPath('data.availability', 'out_of_stock')->assertJsonPath('data.currency', 'USD');
        // Empty stock = not tracked (null, not 0).
        $this->patchJson("/api/v1/products/{$id}", $this->productBody(['stock' => null]), $h)->assertOk()->assertJsonPath('data.stock', null);

        $this->postJson('/api/v1/products', $this->productBody(['sale_price' => 1500]), $h)->assertStatus(422)->assertJsonValidationErrors('sale_price');
        $this->postJson('/api/v1/products', $this->productBody(['stock' => -1]), $h)->assertStatus(422)->assertJsonValidationErrors('stock');
    }

    public function test_store_currency_follows_checkout_settings(): void
    {
        $h = $this->authHeaders();
        $this->getJson('/api/v1/checkout/settings', $h)->assertOk()->assertJsonPath('data.currency', 'INR');
        $this->putJson('/api/v1/checkout/settings', ['currency' => 'EUR'], $h)->assertOk()->assertJsonPath('data.currency', 'EUR');
        $this->postJson('/api/v1/products', $this->productBody(), $h)->assertCreated()->assertJsonPath('data.currency', 'EUR');
        $this->putJson('/api/v1/checkout/settings', ['currency' => 'XYZ'], $h)->assertStatus(422);
    }

    // ─── Bug 3: Meta catalog sync ────────────────────────────────────────────

    public function test_catalog_sync_requires_a_connected_catalog(): void
    {
        $this->postJson('/api/v1/products', $this->productBody(), $this->authHeaders())->assertCreated();
        $this->postJson('/api/v1/products/catalog-sync', [], $this->authHeaders())->assertStatus(409);
    }

    public function test_catalog_sync_pushes_items_batch_and_records_result(): void
    {
        $h = $this->authHeaders();
        $this->business->forceFill(['catalog_id' => '555000111'])->save();
        $ok = $this->postJson('/api/v1/products', $this->productBody(), $h)->json('data.id');
        $noImage = $this->postJson('/api/v1/products', $this->productBody(['name' => 'No photo', 'sku' => 'NP-1', 'image_url' => null]), $h)->json('data.id');

        $res = $this->postJson('/api/v1/products/catalog-sync', [], $h)->assertOk()
            ->assertJsonPath('data.synced', 1)->assertJsonPath('data.failed', 1);
        $this->assertArrayHasKey($noImage, $res->json('data.errors'));

        $calls = array_values(array_filter(self::$sent, fn ($s) => $s[0] === 'wa.graph' && $s[2] === '555000111/items_batch'));
        $this->assertCount(1, $calls);
        $payload = $calls[0][3];
        $this->assertSame('PRODUCT_ITEM', $payload['item_type']);
        $this->assertCount(1, $payload['requests']);
        $item = $payload['requests'][0];
        $this->assertSame('UPDATE', $item['method']);
        $this->assertSame('KUR-1', $item['data']['id']);
        $this->assertSame('1299.00 INR', $item['data']['price']);
        $this->assertSame('999.00 INR', $item['data']['sale_price']);
        $this->assertSame(50, $item['data']['quantity_to_sell_on_facebook']);
        $this->assertSame('https://cdn.example.test/kurta.jpg', $item['data']['image_link']);

        $synced = $this->inTenant(fn () => Product::find($ok));
        $this->assertNotNull($synced->meta_synced_at);
        $this->assertSame('KUR-1', $synced->retailer_id);
        $this->assertNotNull($this->inTenant(fn () => Product::find($noImage))->meta_sync_error);

        // Single-row sync from the row menu: {ids:[id]}.
        $this->postJson('/api/v1/products/catalog-sync', ['ids' => [$ok]], $h)->assertOk()->assertJsonPath('data.synced', 1);
    }

    public function test_catalog_sync_reports_meta_validation_errors(): void
    {
        // Real graph() returns the decoded body; Meta reports per-item problems in validation_status.
        $this->app->instance(WhatsAppCloudService::class, new class extends WhatsAppCloudService
        {
            public function __construct() {}

            public function graph(\App\Models\Business $b, string $method, string $path, array $payload = []): array
            {
                return ['handles' => ['h1'], 'validation_status' => [['retailer_id' => 'KUR-1', 'errors' => [['message' => 'Image is too small.']]]]];
            }
        });
        $h = $this->authHeaders();
        $this->business->forceFill(['catalog_id' => '555000111'])->save();
        $id = $this->postJson('/api/v1/products', $this->productBody(), $h)->json('data.id');

        $this->postJson('/api/v1/products/catalog-sync', [], $h)->assertOk()
            ->assertJsonPath('data.synced', 0)->assertJsonPath("data.errors.{$id}", 'Image is too small.');
        $row = $this->inTenant(fn () => Product::find($id));
        $this->assertNull($row->meta_synced_at);
        $this->assertSame('Image is too small.', $row->meta_sync_error);
    }

    // ─── Bugs 4 + 5: order statuses and the New order form ───────────────────

    public function test_new_order_form_creates_a_manual_order(): void
    {
        $h = $this->authHeaders();
        $conversation = $this->openConversation();
        $kurta = $this->postJson('/api/v1/products', $this->productBody(), $h)->json('data.id');
        $scarf = $this->postJson('/api/v1/products', $this->productBody(['name' => 'Scarf', 'sku' => 'SC-1', 'sale_price' => null, 'price' => 250, 'stock' => null]), $h)->json('data.id');

        // NewOrderDialog body.
        $res = $this->postJson('/api/v1/orders', [
            'contact_id' => $conversation->contact_id,
            'items' => [['product_id' => $kurta, 'quantity' => 2], ['product_id' => $scarf, 'quantity' => 1]],
            'shipping_amount' => 100,
            'shipping_address' => "12 MG Road\nBengaluru",
            'note' => 'Gift wrap',
            'status' => 'processing',
            'payment_status' => 'unpaid',
            'payment_method' => 'cod',
            'notify' => true,
        ], $h)->assertCreated()
            ->assertJsonPath('data.status', 'processing')
            ->assertJsonPath('data.currency', 'INR')
            ->assertJsonPath('data.source', 'manual')
            ->assertJsonPath('data.conversation_id', $conversation->id)
            ->assertJsonPath('data.contact_id', $conversation->contact_id);

        // 2 × 999 (sale price) + 250 + 100 shipping.
        $this->assertEquals(2348, (float) $res->json('data.total_amount'));
        $this->assertEquals(100, (float) $res->json('data.shipping_amount'));
        $this->assertCount(2, $res->json('data.items'));
        $this->assertSame(48, $this->inTenant(fn () => Product::find($kurta))->stock);
        $this->assertNull($this->inTenant(fn () => Product::find($scarf))->stock);
        $this->assertNotEmpty(array_filter(self::$sent, fn ($s) => in_array($s[0], ['out.sendText', 'out.sendTemplate', 'wa.sendTemplate', 'wa.sendText'], true)));

        // The list the Orders table reads.
        $row = $this->getJson('/api/v1/orders?status=processing', $h)->assertOk()->assertJsonCount(1, 'data')->json('data.0');
        foreach (['id', 'status', 'payment_status', 'total_amount', 'currency', 'contact_name', 'contact_phone', 'items', 'ordered_at', 'source'] as $key) {
            $this->assertArrayHasKey($key, $row);
        }

        $this->postJson('/api/v1/orders', ['contact_id' => $conversation->contact_id, 'items' => []], $h)->assertStatus(422);
        $this->postJson('/api/v1/orders', ['contact_id' => $conversation->contact_id, 'items' => [['product_id' => $kurta, 'quantity' => 1]], 'status' => 'shipped'], $h)
            ->assertStatus(422)->assertJsonValidationErrors('status');
    }

    public function test_order_status_select_uses_the_shared_enum(): void
    {
        $h = $this->authHeaders();
        $order = $this->inTenant(fn () => Order::create(['contact_name' => 'Asha', 'total_amount' => 10, 'currency' => 'INR', 'ordered_at' => now()]));
        foreach (['pending', 'processing', 'completed', 'cancelled'] as $status) {
            $this->patchJson("/api/v1/orders/{$order->id}/status", ['status' => $status], $h)->assertOk()->assertJsonPath('data.status', $status);
        }
        foreach (['shipped', 'delivered', 'confirmed'] as $status) {
            $this->patchJson("/api/v1/orders/{$order->id}/status", ['status' => $status], $h)->assertStatus(422);
        }
    }

    // ─── Bug 6: payment requests (kind, not type) ────────────────────────────

    private function fakeRazorpay(): void
    {
        Http::fake([
            'api.razorpay.com/v1/payments/qr_codes*' => Http::response(['id' => 'qr_TEST123', 'image_url' => 'https://rzp.io/qr/qr_TEST123.png', 'status' => 'active', 'items' => [], 'count' => 0]),
            'api.razorpay.com/v1/payments*' => Http::response(['entity' => 'collection', 'count' => 0, 'items' => []]),
            'api.razorpay.com/v1/payment_links*' => Http::response(['id' => 'plink_TEST123', 'short_url' => 'https://rzp.io/i/AbCd123', 'status' => 'cancelled']),
        ]);
    }

    public function test_payment_request_create_list_send_and_cancel_with_front_payloads(): void
    {
        $h = $this->authHeaders();
        $this->fakeRazorpay();
        // payments-overview ConnectForm (Razorpay).
        $this->postJson('/api/v1/connectors/razorpay/connect', ['key_id' => 'rzp_test_ABCdef123', 'key_secret' => 'secret_123456', 'webhook_secret' => 'whsec_1'], $h)
            ->assertOk()->assertJsonPath('data.connected', true);
        $this->getJson('/api/v1/connectors/razorpay/setup', $h)->assertOk()
            ->assertJsonPath('data.webhook_url', rtrim(config('app.url'), '/').'/api/v1/connectors/razorpay/webhook');

        $conversation = $this->openConversation();
        // CreateDialog body (payment link, sent to the chosen contact).
        $link = $this->postJson('/api/v1/payments/razorpay/requests', [
            'kind' => 'payment_link', 'amount' => 499, 'description' => 'Kurta order', 'contact_id' => $conversation->contact_id,
            'send' => true, 'message' => null, 'expiry_minutes' => 1440, 'usage' => 'single_use',
        ], $h)->assertCreated()->assertJsonPath('data.kind', 'payment_link')->json('data.id');
        $this->assertCount(1, array_filter(self::$sent, fn ($s) => $s[0] === 'out.sendText'));

        // QR code, not sent.
        $qr = $this->postJson('/api/v1/payments/razorpay/requests', [
            'kind' => 'qr_code', 'amount' => null, 'description' => 'Counter', 'contact_id' => null,
            'send' => false, 'message' => null, 'expiry_minutes' => null, 'usage' => 'multiple_use',
        ], $h)->assertCreated()->assertJsonPath('data.kind', 'qr_code')->json('data.id');

        $this->getJson('/api/v1/payments/razorpay/requests?kind=payment_link', $h)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $link);
        $this->getJson('/api/v1/payments/razorpay/requests?kind=qr_code', $h)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $qr);

        // SendDialog: {contact_id, message}.
        $this->postJson("/api/v1/payments/razorpay/requests/{$qr}/send", ['contact_id' => $conversation->contact_id, 'message' => 'Scan to pay'], $h)
            ->assertOk()->assertJsonPath('data.id', $qr);
        $this->assertCount(1, array_filter(self::$sent, fn ($s) => $s[0] === 'wa.sendMedia'));
        // A contact without a chat gets a clear 400, not a 500.
        $lonely = $this->makeContact('919800000077');
        $this->postJson("/api/v1/payments/razorpay/requests/{$qr}/send", ['contact_id' => $lonely->id], $h)->assertStatus(400);
        $this->postJson("/api/v1/payments/razorpay/requests/{$qr}/send", [], $h)->assertStatus(422);

        // Cancel.
        $this->postJson("/api/v1/payments/razorpay/requests/{$link}/close", [], $h)->assertOk()->assertJsonPath('data.status', 'cancelled');
    }

    // ─── Bug 7: Creem connect form ───────────────────────────────────────────

    public function test_creem_connect_with_currency_tax_mode_and_categories(): void
    {
        $h = $this->authHeaders();
        Http::fake(['test-api.creem.io/v1/products*' => Http::response(['id' => 'prod_ABC', 'product_url' => 'https://creem.io/p/prod_ABC'])]);

        $this->postJson('/api/v1/connectors/creem/connect', ['api_key' => 'creem_test_abc123', 'webhook_secret' => 'whsec_x'], $h)
            ->assertStatus(422)->assertJsonValidationErrors(['currency', 'tax_mode', 'tax_categories']);

        // payments-overview ConnectForm (Creem).
        $this->postJson('/api/v1/connectors/creem/connect', [
            'api_key' => 'creem_test_abc123', 'webhook_secret' => 'whsec_x', 'currency' => 'EUR', 'tax_mode' => 'exclusive',
            'tax_categories' => ['digital-goods-service', 'saas'],
        ], $h)->assertOk()->assertJsonPath('data.connected', true)->assertJsonPath('data.currency', 'EUR');

        Http::assertSent(fn ($r) => str_contains($r->url(), '/v1/products') && $r['currency'] === 'EUR' && $r['tax_mode'] === 'exclusive');
        $this->getJson('/api/v1/connectors/creem/setup', $h)->assertOk()
            ->assertJsonPath('data.webhook_url', rtrim(config('app.url'), '/').'/api/v1/connectors/creem/webhook');
    }

    // ─── Bugs 9 + 10: checkout settings and storefront ───────────────────────

    public function test_checkout_settings_front_body_round_trips(): void
    {
        $h = $this->authHeaders();
        // SettingsFormCard → toBody(): every field the form holds.
        $body = [
            'currency' => 'INR', 'online_enabled' => true, 'cod_enabled' => true, 'online_payment_provider' => 'razorpay',
            'online_collection_method' => 'payment_link', 'auto_send_payment_link' => true, 'payment_link_expiry_hours' => 24,
            'cod_confirmation_required' => true, 'cod_max_amount' => 5000, 'collect_address' => true,
            'address_capture_method' => 'text', 'address_flow_id' => null, 'address_bot_flow_id' => null,
        ];
        $this->putJson('/api/v1/checkout/settings', $body, $h)->assertOk();
        $got = $this->getJson('/api/v1/checkout/settings', $h)->assertOk()->json('data');
        foreach (['currency', 'online_enabled', 'cod_enabled', 'online_payment_provider', 'online_collection_method', 'auto_send_payment_link', 'cod_confirmation_required', 'collect_address', 'address_capture_method'] as $k) {
            $this->assertSame($body[$k], $got[$k], $k);
        }
        $this->assertEquals(24, $got['payment_link_expiry_hours']);
        $this->assertEquals(5000, $got['cod_max_amount']);
    }

    public function test_storefront_links_and_qr(): void
    {
        $h = $this->authHeaders();
        $this->postJson('/api/v1/products', $this->productBody(), $h)->assertCreated();
        $this->postJson('/api/v1/products', $this->productBody(['name' => 'Hidden', 'sku' => 'H-1', 'is_active' => false]), $h)->assertCreated();

        $this->getJson('/api/v1/checkout/storefront', $h)->assertOk()
            ->assertJsonPath('data.channel_connected', true)
            ->assertJsonPath('data.catalog_connected', false)
            ->assertJsonPath('data.chat_link', 'https://wa.me/919999999999')
            ->assertJsonPath('data.catalog_link', null)
            ->assertJsonPath('data.products_count', 2)
            ->assertJsonPath('data.active_products_count', 1)
            ->assertJsonPath('data.currency', 'INR');

        $this->business->forceFill(['catalog_id' => '555000111'])->save();
        $data = $this->getJson('/api/v1/checkout/storefront', $h)->assertOk()
            ->assertJsonPath('data.catalog_link', 'https://wa.me/c/919999999999')->json('data');
        $this->assertStringStartsWith('data:image/svg+xml', (string) $data['qr_svg']);
        $this->assertNotEmpty($data['share_text']);
    }

    // ─── Bugs 8 + 11: Shopify ────────────────────────────────────────────────

    public function test_shopify_connect_without_shop_explains_how_to_install(): void
    {
        config(['services.shopify.api_key' => 'test-client-id', 'services.shopify.api_secret' => 'shpss_x', 'services.shopify.app_store_url' => null]);
        $res = $this->getJson('/api/v1/connectors/shopify/connect', $this->authHeaders());
        // Either an App Store install URL, or a 400 that tells the merchant what to do (shown as a toast).
        if ($res->status() === 200) {
            $this->assertNotEmpty($res->json('data.url'));
        } else {
            $res->assertStatus(400);
            $this->assertStringContainsString('myshopify.com', $res->json('message'));
        }
    }

    public function test_shopify_stats_report_revenue_in_the_shop_currency(): void
    {
        $h = $this->authHeaders();
        $conn = new ShopifyConnection(['shop_domain' => 'acme.myshopify.com', 'shop_name' => 'Acme', 'access_token_encrypted' => 'shpat_x', 'currency' => 'INR']);
        $conn->business_id = $this->business->id;
        $conn->save();
        $this->inTenant(function () {
            foreach ([['1001', '785.95', 'paid', null], ['1002', '214.05', 'pending', 'pending'], ['1003', '500.00', 'refunded', null]] as [$n, $total, $fin, $cod]) {
                $o = new ShopifyOrder(['shop_domain' => 'acme.myshopify.com', 'shopify_order_id' => 'o'.$n, 'order_number' => $n, 'currency' => 'INR',
                    'total_price' => $total, 'financial_status' => $fin, 'cod_status' => $cod, 'payment_gateway' => $cod ? 'Cash on Delivery (COD)' : 'shopify_payments']);
                $o->business_id = $this->business->id;
                $o->save();
            }
        });

        $stats = $this->getJson('/api/v1/connectors/shopify/stats', $h)->assertOk()
            ->assertJsonPath('data.currency', 'INR')
            ->assertJsonPath('data.orders.total', 3)
            ->assertJsonPath('data.orders.cod_pending', 1);
        // Refunded orders are left out: 785.95 + 214.05.
        $this->assertEquals(1000, $stats->json('data.revenue'));

        $row = $this->getJson('/api/v1/connectors/shopify/orders?cod_status=pending', $h)->assertOk()->assertJsonCount(1, 'data')->json('data.0');
        $this->assertSame('1002', $row['order_number']);
        $this->assertTrue($row['is_cod']);
        $this->assertSame('INR', $row['currency']);
    }

    // ─── Buyer receipt page (/pay/complete) ──────────────────────────────────

    public function test_creem_return_redirects_to_pay_complete_and_public_status_needs_no_session(): void
    {
        config(['services.frontend_url' => 'https://app.example.test']);
        $req = $this->inTenant(function () {
            $r = new CreemPaymentRequest;
            $r->forceFill(['kind' => 'payment_link', 'status' => 'active', 'usage' => 'single_use', 'amount_cents' => 2500,
                'currency' => 'EUR', 'description' => 'Consultation', 'source' => 'manual', 'business_id' => $this->business->id])->save();

            return $r;
        });

        // Unsigned redirect: never trusted, but the buyer still lands on the receipt page for this request.
        $this->get('/api/v1/connectors/creem/return?request_id='.$req->id.'&checkout_id=ch_1&signature=bad')
            ->assertRedirect('https://app.example.test/pay/complete?provider=creem&status=pending&request='.$req->id);

        $this->app['auth']->forgetGuards();
        $url = "/api/v1/connectors/creem/requests/{$req->id}/public-status";
        $this->getJson($url)->assertOk()->assertJsonPath('data.result', 'pending')->assertJsonPath('data.currency', 'EUR')
            ->assertJsonPath('data.merchant', 'Test Biz')->assertJsonPath('data.description', 'Consultation')
            ->assertJsonMissingPath('data.business_id')->assertJsonMissingPath('data.contact_id');
        $this->assertEquals(25, $this->getJson($url)->json('data.amount'));

        $req->forceFill(['status' => 'paid', 'payments_count' => 1, 'amount_received_cents' => 2500, 'paid_at' => now()])->save();
        $this->getJson($url)->assertOk()->assertJsonPath('data.result', 'paid');
        $req->forceFill(['status' => 'expired', 'payments_count' => 0, 'amount_received_cents' => 0])->save();
        $this->getJson($url)->assertOk()->assertJsonPath('data.result', 'failed');
        $this->getJson('/api/v1/connectors/creem/requests/00000000-0000-4000-8000-000000000000/public-status')->assertNotFound();
    }

    public function test_razorpay_link_sends_buyer_to_pay_complete(): void
    {
        config(['services.frontend_url' => 'https://app.example.test']);
        $h = $this->authHeaders();
        $this->fakeRazorpay();
        $this->postJson('/api/v1/connectors/razorpay/connect', ['key_id' => 'rzp_test_ABCdef123', 'key_secret' => 'secret_123456', 'webhook_secret' => 'whsec_1'], $h)->assertOk();
        $id = $this->postJson('/api/v1/payments/razorpay/requests', ['kind' => 'payment_link', 'amount' => 499, 'description' => 'Kurta', 'send' => false], $h)
            ->assertCreated()->json('data.id');

        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/v1/payment_links') && $r->method() === 'POST'
            && $r['callback_url'] === 'https://app.example.test/pay/complete?provider=razorpay&request='.$id && $r['callback_method'] === 'get');

        $this->app['auth']->forgetGuards();
        $res = $this->getJson("/api/v1/connectors/razorpay/requests/{$id}/public-status")->assertOk()
            ->assertJsonPath('data.result', 'pending')->assertJsonPath('data.currency', 'INR')->assertJsonPath('data.provider', 'razorpay');
        $this->assertEquals(499, $res->json('data.amount'));
    }
}
