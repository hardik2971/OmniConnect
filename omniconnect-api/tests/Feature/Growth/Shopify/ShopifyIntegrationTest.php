<?php

namespace Tests\Feature\Growth\Shopify;

use App\Jobs\Shopify\ProcessAbandonedCartJob;
use App\Models\Contact;
use App\Models\ShopifyAbandonedCheckout;
use App\Models\ShopifyAddonSubscription;
use App\Models\ShopifyConnection;
use App\Models\ShopifyOrder;
use App\Models\ShopifySettings;
use App\Models\ShopifyWebhookReceipt;
use App\Services\Shopify\ShopifyAbandonedCartService;
use App\Services\Shopify\ShopifyService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Growth\GrowthTestCase;

class ShopifyIntegrationTest extends GrowthTestCase
{
    private const SECRET = 'shpss_test_secret';

    private const SHOP = 'acme-store.myshopify.com';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.shopify.api_key' => 'test-client-id',
            'services.shopify.api_secret' => self::SECRET,
            'services.frontend_url' => 'https://app.example.test',
        ]);
    }

    private function connectStore(bool $withAddon = true): ShopifyConnection
    {
        $conn = new ShopifyConnection(['shop_domain' => self::SHOP, 'shop_name' => 'Acme', 'access_token_encrypted' => 'shpat_x', 'automations_exempt' => false]);
        $conn->business_id = $this->business->id;
        $conn->save();
        if ($withAddon) {
            $addon = new ShopifyAddonSubscription(['shop_domain' => self::SHOP, 'status' => 'active', 'price_amount' => '4.99', 'currency' => 'USD', 'shopify_charge_id' => 'gid://shopify/AppSubscription/1']);
            $addon->business_id = $this->business->id;
            $addon->save();
        }

        return $conn;
    }

    private function postWebhook(string $uri, array $payload, string $topic, ?string $webhookId = null, ?string $hmac = null)
    {
        $raw = json_encode($payload);
        $server = [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_SHOPIFY_TOPIC' => $topic,
            'HTTP_X_SHOPIFY_SHOP_DOMAIN' => self::SHOP,
            'HTTP_X_SHOPIFY_HMAC_SHA256' => $hmac ?? base64_encode(hash_hmac('sha256', $raw, self::SECRET, true)),
        ];
        if ($webhookId) {
            $server['HTTP_X_SHOPIFY_WEBHOOK_ID'] = $webhookId;
        }

        return $this->call('POST', $uri, [], [], [], $server, $raw);
    }

    private function orderPayload(array $overrides = []): array
    {
        return array_merge([
            'id' => 450789469,
            'name' => '#1001',
            'email' => 'buyer@example.com',
            'phone' => '+919800000001',
            'currency' => 'INR',
            'total_price' => '785.95',
            'financial_status' => 'paid',
            'gateway' => 'shopify_payments',
            'checkout_token' => 'chk_token_1',
            'billing_address' => ['first_name' => 'Asha', 'last_name' => 'Rao', 'country_code' => 'IN'],
            'customer' => ['id' => 777, 'first_name' => 'Asha', 'last_name' => 'Rao'],
            'line_items' => [['title' => 'Tee', 'quantity' => 2, 'price' => '392.97']],
            'order_status_url' => 'https://acme-store.myshopify.com/orders/abc',
        ], $overrides);
    }

    public function test_webhook_with_valid_hmac_stores_order_and_sends_confirmation(): void
    {
        $this->createTenant();
        $this->connectStore();
        $this->makeTemplate('shopify_order_confirmation', ['category' => 'UTILITY', 'components' => [['type' => 'BODY', 'text' => 'Hi {{1}} order {{2}} total {{3}}']]]);

        $this->postWebhook('/api/v1/connectors/shopify/webhook', $this->orderPayload(), 'orders/create', 'wh-1')
            ->assertOk()->assertJsonPath('success', true);

        $order = ShopifyOrder::withoutGlobalScopes()->first();
        $this->assertNotNull($order);
        $this->assertSame($this->business->id, $order->business_id);
        $this->assertSame('#1001', $order->order_number);
        $this->assertSame('+919800000001', $order->customer_phone);
        $this->assertNotNull($order->confirmation_sent_at);
        $this->assertNotNull($order->contact_id);

        $sends = array_values(array_filter(self::$sent, fn ($s) => $s[0] === 'out.sendTemplate'));
        $this->assertCount(1, $sends);
        $this->assertSame('shopify_order_confirmation', $sends[0][2]);
        $this->assertSame('system', $sends[0][4]);
        $this->assertSame(['Asha Rao', '#1001', 'INR 785.95'], array_column($sends[0][3][0]['parameters'], 'text'));

        $contact = Contact::withoutGlobalScopes()->find($order->contact_id);
        $this->assertSame('919800000001', $contact->wa_id);
        $this->assertSame('shopify', $contact->source);
    }

    public function test_automations_do_not_send_without_the_addon_but_order_is_stored(): void
    {
        $this->createTenant();
        $this->connectStore(withAddon: false);
        $this->makeTemplate('shopify_order_confirmation');

        $this->postWebhook('/api/v1/connectors/shopify/webhook', $this->orderPayload(), 'orders/create')->assertOk();

        $this->assertSame(1, ShopifyOrder::withoutGlobalScopes()->count());
        $this->assertSame([], array_filter(self::$sent, fn ($s) => $s[0] === 'out.sendTemplate'));
    }

    public function test_invalid_hmac_is_rejected(): void
    {
        $this->createTenant();
        $this->connectStore();

        $this->postWebhook('/api/v1/connectors/shopify/webhook', $this->orderPayload(), 'orders/create', 'wh-x', 'bm90LXZhbGlk')
            ->assertStatus(401)->assertJsonPath('success', false);
        $this->postWebhook('/api/v1/connectors/shopify/compliance/shop/redact', ['shop_domain' => self::SHOP], 'shop/redact', null, 'bad')
            ->assertStatus(401);

        $this->assertSame(0, ShopifyOrder::withoutGlobalScopes()->count());
        $this->assertSame(1, ShopifyConnection::withoutGlobalScopes()->count());
    }

    public function test_replayed_webhook_id_is_ignored(): void
    {
        $this->createTenant();
        $this->connectStore();
        $this->makeTemplate('shopify_order_confirmation', ['components' => [['type' => 'BODY', 'text' => 'Hi {{1}} {{2}} {{3}}']]]);

        Queue::fake();
        $this->postWebhook('/api/v1/connectors/shopify/webhook', $this->orderPayload(), 'orders/create', 'wh-dup')->assertOk();
        $this->postWebhook('/api/v1/connectors/shopify/webhook', $this->orderPayload(), 'orders/create', 'wh-dup')
            ->assertOk()->assertJsonPath('data.duplicate', true);

        Queue::assertPushed(\App\Jobs\Shopify\ProcessShopifyWebhookJob::class, 1);
        $this->assertSame(1, ShopifyWebhookReceipt::count());
    }

    public function test_abandoned_checkout_schedules_delayed_reminder_and_completion_cancels_it(): void
    {
        $this->createTenant();
        $this->connectStore();
        $this->makeTemplate('shopify_abandoned_cart', ['components' => [['type' => 'BODY', 'text' => 'Hi {{1}} {{2}}']]]);
        $this->inTenant(fn () => ShopifySettings::create(['abandoned_cart_enabled' => true, 'abandoned_cart_delay_minutes' => 30]));

        Queue::fake([ProcessAbandonedCartJob::class]);
        $checkout = [
            'id' => 991, 'token' => 'chk_token_1', 'email' => 'buyer@example.com', 'phone' => '+919800000002',
            'currency' => 'INR', 'total_price' => '500.00', 'abandoned_checkout_url' => 'https://acme-store.myshopify.com/recover/abc',
            'buyer_accepts_marketing' => true,
            'billing_address' => ['first_name' => 'Ravi', 'last_name' => 'K', 'country_code' => 'IN'],
            'line_items' => [['title' => 'Mug', 'quantity' => 1, 'price' => '500.00']],
        ];
        $this->postWebhook('/api/v1/connectors/shopify/webhook', $checkout, 'checkouts/create', 'wh-c1')->assertOk();
        $this->postWebhook('/api/v1/connectors/shopify/webhook', $checkout, 'checkouts/update', 'wh-c2')->assertOk();

        Queue::assertPushed(ProcessAbandonedCartJob::class, 1);
        Queue::assertPushed(ProcessAbandonedCartJob::class, function (ProcessAbandonedCartJob $job) {
            $delaySeconds = $job->delay instanceof \DateTimeInterface ? $job->delay->getTimestamp() - time() : (int) $job->delay;

            return $job->businessId === $this->business->id && $delaySeconds >= 29 * 60 && $delaySeconds <= 30 * 60;
        });
        $row = ShopifyAbandonedCheckout::withoutGlobalScopes()->first();
        $this->assertTrue($row->job_scheduled);
        $this->assertSame('pending', $row->status);

        // The job fires: consented buyer → recovery template sent.
        (new ProcessAbandonedCartJob($this->business->id, $row->id))->handle(app(ShopifyAbandonedCartService::class));
        $this->assertSame('recovered', $row->fresh()->status);
        $sends = array_values(array_filter(self::$sent, fn ($s) => $s[0] === 'out.sendTemplate'));
        $this->assertSame('shopify_abandoned_cart', $sends[0][2]);

        // A second checkout that converts before the job fires is never messaged.
        $checkout2 = ['token' => 'chk_token_2', 'id' => 992] + $checkout;
        $this->postWebhook('/api/v1/connectors/shopify/webhook', $checkout2, 'checkouts/create', 'wh-c3')->assertOk();
        $this->postWebhook('/api/v1/connectors/shopify/webhook', $this->orderPayload(['id' => 1234, 'checkout_token' => 'chk_token_2']), 'orders/create', 'wh-o2')->assertOk();
        $row2 = ShopifyAbandonedCheckout::withoutGlobalScopes()->where('checkout_token', 'chk_token_2')->first();
        $this->assertSame('completed', $row2->status);
        self::$sent = [];
        (new ProcessAbandonedCartJob($this->business->id, $row2->id))->handle(app(ShopifyAbandonedCartService::class));
        $this->assertSame('completed', $row2->fresh()->status);
        $this->assertSame([], self::$sent);
    }

    public function test_compliance_shop_redact_deletes_shop_data(): void
    {
        $this->createTenant();
        $this->connectStore();
        $this->makeTemplate('shopify_order_confirmation', ['components' => [['type' => 'BODY', 'text' => 'Hi {{1}} {{2}} {{3}}']]]);
        $this->postWebhook('/api/v1/connectors/shopify/webhook', $this->orderPayload(), 'orders/create')->assertOk();
        $this->inTenant(fn () => ShopifyAbandonedCheckout::create(['shop_domain' => self::SHOP, 'checkout_token' => 't9', 'customer_phone' => '+919800000001', 'status' => 'pending']));
        $contactId = ShopifyOrder::withoutGlobalScopes()->first()->contact_id;

        $this->postWebhook('/api/v1/connectors/shopify/compliance/shop/redact', ['shop_id' => 1, 'shop_domain' => self::SHOP], 'shop/redact')
            ->assertOk();

        $this->assertSame(0, ShopifyOrder::withoutGlobalScopes()->count());
        $this->assertSame(0, ShopifyAbandonedCheckout::withoutGlobalScopes()->count());
        $this->assertSame(0, ShopifyConnection::withoutGlobalScopes()->count());
        $contact = Contact::withoutGlobalScopes()->find($contactId);
        $this->assertSame('Redacted customer', $contact->name);
        $this->assertStringStartsWith('redacted-', $contact->wa_id);
        $this->assertFalse($contact->allow_campaign);
    }

    public function test_compliance_data_request_emails_export_and_customer_redact_removes_customer(): void
    {
        Mail::fake();
        $this->createTenant();
        $conn = $this->connectStore();
        $conn->update(['shop_email' => 'owner@acme.test']);
        $this->inTenant(fn () => ShopifyOrder::create(['shop_domain' => self::SHOP, 'shopify_order_id' => '1', 'email' => 'buyer@example.com', 'customer_phone' => '+919800000001']));
        $this->inTenant(fn () => ShopifyOrder::create(['shop_domain' => self::SHOP, 'shopify_order_id' => '2', 'email' => 'other@example.com', 'customer_phone' => '+919800000009']));

        $payload = ['shop_domain' => self::SHOP, 'customer' => ['id' => 777, 'email' => 'buyer@example.com'], 'data_request' => ['id' => 55]];
        $this->postWebhook('/api/v1/connectors/shopify/compliance/customers/data-request', $payload, 'customers/data_request')->assertOk();
        Mail::assertSent(\App\Mail\Shopify\ShopifyDataRequestMail::class, fn ($m) => $m->hasTo('owner@acme.test') && $m->recordCount === 1);

        $this->postWebhook('/api/v1/connectors/shopify/compliance/customers/redact', $payload + ['orders_to_redact' => []], 'customers/redact')->assertOk();
        $this->assertSame(['2'], ShopifyOrder::withoutGlobalScopes()->pluck('shopify_order_id')->all());
    }

    public function test_status_endpoint(): void
    {
        $this->createTenant();
        $this->getJson('/api/v1/connectors/shopify/status', $this->authHeaders())
            ->assertOk()->assertJsonPath('data.connected', false);

        $this->connectStore();
        $this->getJson('/api/v1/connectors/shopify/status', $this->authHeaders())
            ->assertOk()
            ->assertJsonPath('data.connected', true)
            ->assertJsonPath('data.shop_domain', self::SHOP)
            ->assertJsonMissingPath('data.access_token_encrypted');
    }

    public function test_oauth_callback_stores_pending_store_and_claim_binds_it(): void
    {
        $this->createTenant();
        Queue::fake();
        Http::fake([
            self::SHOP.'/admin/oauth/access_token' => Http::response(['access_token' => 'shpat_new', 'scope' => 'read_orders,write_orders']),
            self::SHOP.'/admin/api/*' => Http::response(['data' => ['shop' => ['id' => 'gid://shopify/Shop/1', 'name' => 'Acme', 'email' => 'owner@acme.test', 'currencyCode' => 'INR', 'myshopifyDomain' => self::SHOP]]]),
        ]);

        $connect = $this->getJson('/api/v1/connectors/shopify/connect?shop=acme-store', $this->authHeaders())->assertOk();
        parse_str(parse_url($connect->json('data.url'), PHP_URL_QUERY), $authorize);
        $this->assertSame('test-client-id', $authorize['client_id']);

        $query = ['code' => 'abc', 'shop' => self::SHOP, 'state' => $authorize['state'], 'timestamp' => '1700000000'];
        ksort($query);
        $query['hmac'] = hash_hmac('sha256', urldecode(http_build_query($query)), self::SECRET);
        $redirect = $this->get('/api/v1/connectors/shopify/callback?'.http_build_query($query));
        $redirect->assertRedirect();
        $location = $redirect->headers->get('Location');
        $this->assertStringStartsWith('https://app.example.test/shopify/finish?', $location);
        parse_str(parse_url($location, PHP_URL_QUERY), $finish);
        $this->assertArrayHasKey('token', $finish);

        $pending = ShopifyConnection::withoutGlobalScopes()->first();
        $this->assertNull($pending->business_id);
        $this->assertSame('shpat_new', $pending->access_token_encrypted);
        $this->assertNotSame('shpat_new', \DB::table('shopify_connections')->value('access_token_encrypted'));
        Queue::assertPushed(\App\Jobs\Shopify\RegisterShopifyWebhooksJob::class);

        $this->postJson('/api/v1/connectors/shopify/claim', ['token' => $finish['token']], $this->authHeaders())
            ->assertOk()->assertJsonPath('data.shop_domain', self::SHOP);
        $this->assertSame($this->business->id, $pending->fresh()->business_id);

        // Tampered HMAC → failure page, no new rows.
        $query['hmac'] = str_repeat('0', 64);
        $this->get('/api/v1/connectors/shopify/callback?'.http_build_query($query))
            ->assertRedirect('https://app.example.test/shopify/finish?error=1');
    }

    public function test_settings_update_requires_automations_access_and_addon_checkout(): void
    {
        $this->createTenant();
        $this->connectStore(withAddon: false);

        $this->putJson('/api/v1/connectors/shopify/settings', ['abandoned_cart_enabled' => true], $this->authHeaders())
            ->assertStatus(403);

        // One fake for the whole flow: answer by GraphQL operation.
        Http::fake(function (\Illuminate\Http\Client\Request $request) {
            $query = $request->data()['query'] ?? '';
            if (str_contains($query, 'appSubscriptionCreate')) {
                return Http::response(['data' => ['appSubscriptionCreate' => [
                    'appSubscription' => ['id' => 'gid://shopify/AppSubscription/9'],
                    'confirmationUrl' => 'https://acme-store.myshopify.com/admin/charges/9/confirm',
                    'userErrors' => [],
                ]]]);
            }

            return Http::response(['data' => ['node' => ['id' => 'gid://shopify/AppSubscription/9', 'status' => 'ACTIVE', 'currentPeriodEnd' => now()->addDays(30)->toIso8601String()]]]);
        });
        $start = $this->postJson('/api/v1/connectors/shopify/addon', [], $this->authHeaders())
            ->assertOk()->assertJsonPath('data.confirmation_url', 'https://acme-store.myshopify.com/admin/charges/9/confirm');
        $addonId = $start->json('data.addon_id');
        // Approval returns the merchant to the Shopify store page, which verifies the charge.
        Http::assertSent(fn ($r) => str_contains($r->data()['query'] ?? '', 'appSubscriptionCreate')
            && (((array) ($r->data()['variables'] ?? []))['returnUrl'] ?? null) === 'https://app.example.test/commerce/shopify?shopify_addon_id='.$addonId);
        $this->assertSame('pending', ShopifyAddonSubscription::withoutGlobalScopes()->find($addonId)->status);

        $this->postJson('/api/v1/connectors/shopify/addon/verify', ['addon_id' => $addonId], $this->authHeaders())
            ->assertOk()->assertJsonPath('data.status', 'active');

        $this->putJson('/api/v1/connectors/shopify/settings', ['abandoned_cart_enabled' => true, 'abandoned_cart_delay_minutes' => 2], $this->authHeaders())
            ->assertOk()->assertJsonPath('data.abandoned_cart_enabled', true)->assertJsonPath('data.abandoned_cart_delay_minutes', 5);
        $this->getJson('/api/v1/connectors/shopify/addon', $this->authHeaders())->assertOk()->assertJsonPath('data.source', 'addon');
    }

    public function test_templates_provision_creates_templates_via_graph(): void
    {
        $this->createTenant();
        $this->postJson('/api/v1/connectors/shopify/templates/provision', [], $this->authHeaders())->assertOk();

        $graphCalls = array_filter(self::$sent, fn ($s) => $s[0] === 'wa.graph');
        $this->assertCount(8, $graphCalls);
        $this->assertSame('9876543210/message_templates', array_values($graphCalls)[0][2]);
        $status = $this->getJson('/api/v1/connectors/shopify/templates', $this->authHeaders())->assertOk()->json('data.templates');
        $this->assertSame(['pending'], array_values(array_unique(array_column($status, 'status'))));

        // Idempotent: nothing created a second time.
        self::$sent = [];
        $this->postJson('/api/v1/connectors/shopify/templates/provision', [], $this->authHeaders())->assertOk();
        $this->assertSame([], self::$sent);
        $this->assertSame(8, $this->inTenant(fn () => \App\Models\MessageTemplate::count()));
    }
}
