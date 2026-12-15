<?php

namespace Tests\Feature\Growth\Commerce;

use App\Models\Contact;
use App\Models\Product;
use App\Models\WoocommerceConnection;
use App\Models\WoocommerceOrder;
use App\Support\SafeUrlFetcher;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Growth\GrowthTestCase;

class WooCommerceTest extends GrowthTestCase
{
    private const KEYS = ['store_url' => 'shop.test/wp-admin/', 'consumer_key' => 'ck_abc123', 'consumer_secret' => 'cs_def456'];

    /** The store's own data, changed by the tests. */
    private array $products = [];

    private array $orders = [];

    private int $status = 200;

    private array $calls = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->createTenant(['owner'], ['trial_ends_at' => now()->addDays(7)]);
        $this->app->bind(SafeUrlFetcher::class, fn () => new class extends SafeUrlFetcher
        {
            protected function resolve(string $host): array
            {
                return $host === 'inside.test' ? ['10.0.0.5'] : ['93.184.216.34'];
            }
        });
        $this->products = [$this->product(1, 'Green &amp; tea'), $this->product(2, 'Cup', ['regular_price' => '20', 'price' => '15', 'manage_stock' => true, 'stock_quantity' => 3])];
        $this->orders = [$this->order(7001, 'processing')];
        Http::fake(function (Request $r) {
            $path = substr(parse_url($r->url(), PHP_URL_PATH), strlen('/wp-json/wc/v3/'));
            parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);
            $this->calls[] = [$r->method(), $path, $q, $r->data()];
            if ($this->status !== 200) {
                return Http::response(['code' => 'x'], $this->status);
            }
            $page = fn (array $rows) => Http::response(array_slice($rows, ($q['page'] - 1) * $q['per_page'], $q['per_page']));

            return match (true) {
                $path === 'settings/general/woocommerce_currency' => Http::response(['value' => 'INR']),
                $path === 'products' => $page($this->products),
                $path === 'orders' => $page($this->orders),
                $path === 'webhooks' => Http::response(['id' => count($this->calls)], 201),
                str_starts_with($path, 'webhooks/') => Http::response(['id' => 1, 'status' => 'active', 'delivery_url' => 'x']),
                str_starts_with($path, 'coupons') => Http::response(['id' => 99], 201),
                default => Http::response(['code' => 'rest_no_route'], 404),
            };
        });
    }

    private function product(int $id, string $name, array $extra = []): array
    {
        return $extra + ['id' => $id, 'name' => $name, 'status' => 'publish', 'sku' => 'SKU-'.$id, 'price' => '10', 'regular_price' => '10',
            'stock_status' => 'instock', 'manage_stock' => false, 'short_description' => '<p>Nice <b>thing</b></p>', 'permalink' => 'https://shop.test/p/'.$id,
            'images' => [['src' => 'https://shop.test/'.$id.'.jpg']], 'date_modified_gmt' => '2026-01-01T10:00:00'];
    }

    private function order(int $id, string $status, array $extra = []): array
    {
        return $extra + ['id' => $id, 'number' => (string) $id, 'status' => $status, 'currency' => 'INR', 'total' => '250.00', 'discount_total' => '0',
            'date_created_gmt' => now()->utc()->format('Y-m-d\TH:i:s'), 'date_modified_gmt' => now()->utc()->format('Y-m-d\TH:i:s'), 'payment_method_title' => 'Card',
            'billing' => ['first_name' => 'Asha', 'last_name' => 'Rao', 'phone' => '98000 00001', 'country' => 'IN', 'email' => 'asha@example.com'],
            'line_items' => [['name' => 'Cup', 'quantity' => 2, 'total' => '250.00', 'sku' => 'SKU-2']]];
    }

    private function connect(): WoocommerceConnection
    {
        $this->postJson('/api/v1/connectors/woocommerce/connect', self::KEYS, $this->authHeaders())->assertOk()->assertJsonPath('data.connected', true);

        return WoocommerceConnection::withoutGlobalScopes()->firstOrFail();
    }

    private function deliver(WoocommerceConnection $c, string $topic, array $payload, ?string $secret = null)
    {
        $raw = json_encode($payload);

        return $this->call('POST', '/api/v1/connectors/woocommerce/webhook/'.$c->id, [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_WC_WEBHOOK_TOPIC' => $topic,
            'HTTP_X_WC_WEBHOOK_SIGNATURE' => base64_encode(hash_hmac('sha256', $raw, $secret ?? $c->webhook_secret_encrypted, true)),
        ], $raw);
    }

    public function test_connecting_copies_products_and_orders_and_never_shows_the_keys(): void
    {
        $c = $this->connect();
        $this->assertSame('https://shop.test', $c->store_url);
        $this->assertStringNotContainsString('ck_abc', $c->getRawOriginal('consumer_key_encrypted'));

        $status = $this->getJson('/api/v1/connectors/woocommerce/status', $this->authHeaders())->assertOk()
            ->assertJsonPath('data.sync_status', 'idle')->assertJsonPath('data.products_count', 2)->assertJsonPath('data.orders_count', 1);
        $this->assertNotNull($status->json('data.last_synced_at'));
        $this->assertStringNotContainsString('cs_def', $status->getContent());

        $rows = collect($this->getJson('/api/v1/products?source=woocommerce', $this->authHeaders())->json('data'))->keyBy('sku');
        $this->assertSame('Green & tea', $rows['SKU-1']['name']);
        $this->assertSame('Nice thing', $rows['SKU-1']['description']);
        $this->assertNull($rows['SKU-1']['stock']);
        $this->assertSame(['20.00', '15.00', 3], [$rows['SKU-2']['price'], $rows['SKU-2']['sale_price'], $rows['SKU-2']['stock']]);
        $this->getJson('/api/v1/connectors/woocommerce/orders?search=asha', $this->authHeaders())->assertJsonPath('data.0.order_number', '7001')->assertJsonPath('data.0.customer_phone', '+919800000001');
        // Copying old orders messages nobody.
        $this->assertEmpty(array_filter(self::$sent, fn ($s) => str_starts_with($s[0], 'out.')));
    }

    public function test_bad_addresses_and_keys_are_explained_and_nothing_is_saved(): void
    {
        $try = fn (array $x) => $this->postJson('/api/v1/connectors/woocommerce/connect', $x + self::KEYS, $this->authHeaders())->assertUnprocessable();
        $try(['store_url' => 'http://shop.test']);
        $try(['store_url' => 'https://inside.test'])->assertJsonPath('message', 'This address points to a private network, which is not allowed.');
        $try(['consumer_key' => 'nope']);
        $this->status = 401;
        $this->assertStringContainsString('did not accept these keys', $try([])->json('message'));
        $this->assertSame(0, WoocommerceConnection::withoutGlobalScopes()->count());
    }

    public function test_a_large_store_is_read_page_by_page_and_gone_products_leave(): void
    {
        $this->products = array_map(fn ($i) => $this->product($i, 'P'.$i), range(1, 120));
        $c = $this->connect();
        $this->assertSame(120, Product::withoutGlobalScopes()->count());

        $mine = $this->inTenant(fn () => Product::create(['name' => 'My own', 'price' => 1]));
        $this->products = array_slice($this->products, 0, 60);
        $this->travel(5)->minutes();
        $this->calls = [];
        $this->postJson('/api/v1/connectors/woocommerce/sync', [], $this->authHeaders())->assertOk();
        $this->assertSame(61, Product::withoutGlobalScopes()->count());
        $this->assertNotNull($mine->fresh());
        $orders = collect($this->calls)->firstWhere(1, 'orders');
        $this->assertArrayHasKey('modified_after', $orders[2]);

        // A failing store leaves the products alone and says what happened.
        $this->status = 500;
        $this->travel(5)->minutes();
        $this->postJson('/api/v1/connectors/woocommerce/sync', [], $this->authHeaders());
        $this->assertSame(61, Product::withoutGlobalScopes()->count());
        $this->assertSame('failed', $c->refresh()->sync_status);
        $this->assertStringContainsString('500', $c->sync_error);
    }

    public function test_deliveries_are_checked_and_applied_in_order(): void
    {
        $c = $this->connect();
        $this->deliver($c, 'product.updated', $this->product(1, 'Forged', ['date_modified_gmt' => '2026-02-01T10:00:00']), 'wrong')->assertStatus(401);
        $this->deliver($c, 'product.updated', $this->product(1, 'Newer', ['date_modified_gmt' => '2026-02-01T10:00:00']))->assertOk();
        $this->deliver($c, 'product.updated', $this->product(1, 'Older', ['date_modified_gmt' => '2026-01-15T10:00:00']))->assertOk();
        $name = fn () => Product::withoutGlobalScopes()->where('external_id', 'shop.test#1')->value('name');
        $this->assertSame('Newer', $name());
        $this->deliver($c, 'product.updated', $this->product(1, 'Newer', ['status' => 'draft', 'date_modified_gmt' => '2026-02-02T10:00:00']))->assertOk();
        $this->assertNull($name());
        $this->deliver($c, 'product.deleted', ['id' => 2])->assertOk();
        $this->assertSame(0, Product::withoutGlobalScopes()->count());

        // The unsigned check WooCommerce makes when a webhook is added.
        $this->call('POST', '/api/v1/connectors/woocommerce/webhook/'.$c->id, [], [], [], ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'], 'webhook_id=5')->assertOk();
        $this->postJson('/api/v1/connectors/woocommerce/webhook/'.fake()->uuid(), [])->assertNotFound();
    }

    public function test_order_messages_go_out_once_and_only_when_turned_on(): void
    {
        $c = $this->connect();
        $contact = $this->makeContact('919800000001');
        $this->makeInbound($contact, 'hi'); // inside 24 hours, so plain text is allowed
        $texts = fn () => count(array_filter(self::$sent, fn ($s) => $s[0] === 'out.sendText'));

        $this->deliver($c, 'order.created', $this->order(8001, 'processing'))->assertOk();
        $this->assertSame(0, $texts());

        $this->putJson('/api/v1/connectors/woocommerce/settings', ['order_messages' => true], $this->authHeaders())->assertOk()->assertJsonPath('data.order_messages', true);
        $this->deliver($c, 'order.created', $this->order(8002, 'pending'))->assertOk();
        $this->assertSame(0, $texts());
        $this->deliver($c, 'order.updated', $this->order(8002, 'processing'))->assertOk();
        $this->deliver($c, 'order.updated', $this->order(8002, 'processing'))->assertOk();
        $this->assertSame(1, $texts());
        $this->assertStringContainsString('#8002', collect(self::$sent)->where(0, 'out.sendText')->last()[2]);
        $row = WoocommerceOrder::withoutGlobalScopes()->where('external_id', 'shop.test#8002')->first();
        $this->assertSame($contact->id, $row->contact_id);
        $this->assertSame(1, Contact::withoutGlobalScopes()->count());

        $seen = $this->getJson("/api/v1/contacts/{$contact->id}/commerce", $this->authHeaders())->assertOk()->json('data.orders');
        $this->assertContains('#8002', array_column($seen, 'number'));
        $this->assertContains('#7001', array_column($seen, 'number')); // matched by phone
    }

    public function test_store_products_are_read_only_until_the_store_leaves(): void
    {
        $this->connect();
        $p = Product::withoutGlobalScopes()->where('external_id', 'shop.test#1')->first();
        $url = '/api/v1/products/'.$p->id;
        $this->patchJson($url, ['name' => 'Mine', 'price' => 1, 'is_active' => false], $this->authHeaders())->assertOk()
            ->assertJsonPath('data.name', 'Green & tea')->assertJsonPath('data.price', '10.00')->assertJsonPath('data.is_active', false);
        $this->deleteJson($url, [], $this->authHeaders())->assertStatus(409);

        $this->postJson('/api/v1/connectors/woocommerce/disconnect', [], $this->authHeaders())->assertOk()->assertJsonPath('data.connected', false);
        $this->assertCount(5, array_filter($this->calls, fn ($c) => $c[0] === 'DELETE' && str_starts_with($c[1], 'webhooks/')));
        $this->patchJson($url, ['name' => 'Mine'], $this->authHeaders())->assertJsonPath('data.name', 'Mine');
        $this->deleteJson($url, [], $this->authHeaders())->assertOk();
    }

    public function test_discount_codes_are_copied_into_the_store(): void
    {
        $this->connect();
        $make = fn (array $x) => $this->postJson('/api/v1/discount-codes', $x, $this->authHeaders())->assertCreated();
        $id = $make(['type' => 'percent', 'value' => 10, 'code' => 'TEN10', 'max_uses' => 5])->assertJsonPath('data.woocommerce_coupon_id', '99')->json('data.id');
        $coupon = collect($this->calls)->firstWhere(1, 'coupons')[3];
        $this->assertSame(['TEN10', 'percent', 5, 1], [$coupon['code'], $coupon['discount_type'], $coupon['usage_limit'], $coupon['usage_limit_per_user']]);
        $make(['type' => 'fixed', 'value' => 10, 'currency' => 'USD', 'code' => 'USD10'])->assertJsonPath('data.woocommerce_coupon_id', null);

        $this->patchJson('/api/v1/discount-codes/'.$id, ['is_active' => false], $this->authHeaders())->assertOk();
        $this->assertLessThan(now()->format('Y-m-d\TH:i:s'), collect($this->calls)->firstWhere(1, 'coupons/99')[3]['date_expires_gmt']);

        // If the store can't be reached, the code is not deleted behind its back.
        $this->status = 500;
        $this->deleteJson('/api/v1/discount-codes/'.$id, [], $this->authHeaders())->assertStatus(409);
        $this->status = 200;
        $this->deleteJson('/api/v1/discount-codes/'.$id, [], $this->authHeaders())->assertOk();
    }

    public function test_only_administrators_connect_a_store(): void
    {
        $this->createTenant(['operator'], ['trial_ends_at' => now()->addDays(7)]);
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/connectors/woocommerce/connect', self::KEYS, $this->authHeaders())->assertForbidden();
        $this->getJson('/api/v1/connectors/woocommerce/status', $this->authHeaders())->assertOk()->assertJsonPath('data.connected', false);
    }
}
