<?php

namespace Tests\Feature\Growth\Commerce;

use App\Events\Domain\InboundMessageReceived;
use App\Listeners\Commerce\HandleCatalogInbound;
use App\Models\Conversation;
use App\Models\DiscountCode;
use App\Models\Message;
use App\Models\Order;
use App\Models\Product;
use App\Services\Commerce\CatalogCheckoutService;
use Tests\Feature\Growth\GrowthTestCase;

class DiscountCodesTest extends GrowthTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->createTenant(['owner'], ['trial_ends_at' => now()->addDays(7), 'catalog_id' => '555001']);
    }

    private function makeCode(array $data = []): array
    {
        return $this->postJson('/api/v1/discount-codes', $data + ['type' => 'percent', 'value' => 20, 'code' => 'save20', 'valid_days' => 7], $this->authHeaders())
            ->assertCreated()->json('data');
    }

    private function inbound(Conversation $c, array $attrs): Message
    {
        $m = $this->inTenant(fn () => Message::create($attrs + [
            'conversation_id' => $c->id, 'wamid' => 'wamid.'.uniqid(), 'direction' => 'inbound', 'sender_type' => 'contact', 'status' => 'received', 'type' => 'text',
        ]));
        (new HandleCatalogInbound)->handle(new InboundMessageReceived($m));

        return $m;
    }

    private function placeOrder(Conversation $c, float $price, int $quantity = 1): Order
    {
        $m = $this->inbound($c, ['type' => 'order', 'payload' => ['order' => ['catalog_id' => '555001', 'product_items' => [
            ['product_retailer_id' => 'TEA-1', 'quantity' => $quantity, 'item_price' => $price, 'currency' => 'INR'],
        ]]]]);

        return Order::withoutGlobalScopes()->where('wamid', $m->wamid)->firstOrFail();
    }

    private function chat(string $waId = '919800000001'): Conversation
    {
        return Conversation::withoutGlobalScopes()->find($this->makeInbound($this->makeContact($waId), 'hi')->conversation_id);
    }

    private function lastText(): string
    {
        return collect(self::$sent)->where(0, 'out.sendText')->last()[2];
    }

    public function test_codes_are_checked_made_and_listed(): void
    {
        $this->assertSame('SAVE20', $this->makeCode()['code']);
        $auto = $this->makeCode(['value' => 15, 'code' => '']);
        $this->assertMatchesRegularExpression('/^SAVE15-[A-Z0-9]{4}$/', $auto['code']);
        $fixed = $this->makeCode(['type' => 'fixed', 'value' => 500, 'code' => 'FLAT-500', 'valid_days' => null]);
        $this->assertSame('INR', $fixed['currency']);
        $this->assertNull($fixed['expires_at']);

        foreach ([['value' => 101], ['value' => 0], ['code' => 'Save20'], ['code' => 'stop'], ['code' => 'AB'], ['code' => 'two words'], ['type' => 'other']] as $bad) {
            $this->postJson('/api/v1/discount-codes', $bad + ['type' => 'percent', 'value' => 10, 'code' => 'FINE1'], $this->authHeaders())->assertUnprocessable();
        }

        $this->patchJson('/api/v1/discount-codes/'.$auto['id'], ['is_active' => false], $this->authHeaders())->assertOk()->assertJsonPath('data.is_active', false);
        $this->assertCount(2, $this->getJson('/api/v1/discount-codes?state=active', $this->authHeaders())->json('data'));
        $this->getJson('/api/v1/discount-codes?state=ended', $this->authHeaders())->assertJsonPath('data.0.code', $auto['code'])->assertJsonPath('data.0.uses_count', 0);

        // Another business neither sees nor clashes with them.
        $this->createTenant(['owner'], ['trial_ends_at' => now()->addDays(7)]);
        $this->app['auth']->forgetGuards();
        $this->assertCount(0, $this->getJson('/api/v1/discount-codes', $this->authHeaders())->json('data'));
        $this->makeCode();
    }

    public function test_a_sent_code_comes_off_the_next_whatsapp_order(): void
    {
        $code = $this->makeCode();
        $chat = $this->chat();
        $this->postJson("/api/v1/conversations/{$chat->id}/send-discount", ['discount_code_id' => $code['id'], 'note' => 'For you'], $this->authHeaders())->assertCreated();
        $this->assertStringContainsString('20% off with the code *SAVE20*', $this->lastText());
        $this->assertStringStartsWith('For you', $this->lastText());

        $order = $this->placeOrder($chat, 120, 2);
        $this->assertEquals(48, (float) $order->discount_amount);
        $this->assertEquals(192, (float) $order->total_amount);
        $this->assertStringContainsString('192', $this->lastText());
        $this->assertNull($chat->refresh()->discount_code_id);

        // Used once: the next order is full price, and typing it again says why.
        $this->travel(5)->seconds(); // orders of the same second have no order
        $this->assertNull($this->placeOrder($chat, 100)->discount_code);
        $this->inbound($chat, ['text' => 'save20']);
        $this->assertStringContainsString('already used once', $this->lastText());

        // A cancelled order gives the use back.
        $this->patchJson("/api/v1/orders/{$order->id}/status", ['status' => 'cancelled'], $this->authHeaders())->assertOk();
        $this->inbound($chat, ['text' => ' SAVE20 ']);
        $this->assertStringContainsString('SAVE20 applied to your order', $this->lastText());
        $this->assertStringContainsString('80', $this->lastText());
    }

    public function test_a_typed_code_waits_for_an_order_and_keeps_bots_quiet(): void
    {
        $this->makeCode(['min_order_amount' => 300]);
        $chat = $this->chat();
        $typed = $this->inbound($chat, ['text' => 'Save20']);
        $this->assertTrue(CatalogCheckoutService::isCheckoutReply($typed));
        $this->assertStringContainsString('next order', $this->lastText());

        // Too small an order: the code stays for a bigger one.
        $this->assertNull($this->placeOrder($chat, 100)->discount_code);
        $this->assertNotNull($chat->refresh()->discount_code_id);
        $this->assertEquals(400, (float) $this->placeOrder($chat, 500)->total_amount);

        // Anything else is not a code.
        $other = $this->inbound($chat, ['text' => 'SAVE21']);
        $this->assertFalse(CatalogCheckoutService::isCheckoutReply($other));
        $this->assertFalse(CatalogCheckoutService::isCheckoutReply($this->inbound($chat, ['text' => 'can I use save20'])));
    }

    public function test_limits_hold(): void
    {
        $code = $this->makeCode(['max_uses' => 1]);
        [$a, $b] = [$this->chat(), $this->chat('919800000002')];
        foreach ([$a, $b] as $c) {
            $this->inbound($c, ['text' => 'SAVE20']);
        }
        $this->assertNotNull($this->placeOrder($a, 100)->discount_code);
        $this->assertNull($this->placeOrder($b, 100)->discount_code);
        $this->inbound($b, ['text' => 'SAVE20']);
        $this->assertStringContainsString('used up', $this->lastText());

        DiscountCode::withoutGlobalScopes()->whereKey($code['id'])->update(['expires_at' => now()->subMinute()]);
        $this->inbound($b, ['text' => 'SAVE20']);
        $this->assertStringContainsString('expired', $this->lastText());
        $this->postJson("/api/v1/conversations/{$b->id}/send-discount", ['discount_code_id' => $code['id']], $this->authHeaders())->assertUnprocessable();
    }

    public function test_a_code_that_covers_everything_leaves_nothing_to_pay(): void
    {
        $this->putJson('/api/v1/checkout/settings', ['auto_send_payment_link' => true, 'collect_address' => false], $this->authHeaders())->assertOk();
        $this->makeCode(['value' => 100, 'code' => 'FREE100']);
        $chat = $this->chat();
        $this->inbound($chat, ['text' => 'FREE100']);
        $order = $this->placeOrder($chat, 100);
        $this->assertEquals(0, (float) $order->total_amount);
        $this->assertSame('paid', $order->payment_status);
        $this->assertStringContainsString('nothing to pay', $this->lastText());
    }

    public function test_manual_orders_take_a_code(): void
    {
        $this->makeCode(['code' => 'FLAT-50', 'type' => 'fixed', 'value' => 50]);
        $contact = $this->makeContact();
        $product = $this->inTenant(fn () => Product::create(['name' => 'Tea', 'price' => 30, 'currency' => 'INR', 'stock' => 5]));
        $check = fn (string $code, float $sum, string $currency = 'INR') => $this->getJson('/api/v1/discount-codes/check?'.http_build_query(['code' => $code, 'subtotal' => $sum, 'currency' => $currency]), $this->authHeaders())->json('data');
        $this->assertEquals(50, $check('flat-50', 90)['amount']);
        $this->assertEquals(30, $check('FLAT-50', 30)['amount']);
        $this->assertFalse($check('FLAT-50', 90, 'USD')['valid']);
        $this->assertSame('There is no such code.', $check('NOPE', 90)['error']);

        $body = ['contact_id' => $contact->id, 'items' => [['product_id' => $product->id, 'quantity' => 3]], 'shipping_amount' => 10];
        $this->postJson('/api/v1/orders', $body + ['discount_code' => 'NOPE'], $this->authHeaders())->assertStatus(422)->assertJsonPath('message', 'There is no such code.');
        $this->assertSame(5, Product::withoutGlobalScopes()->find($product->id)->stock);
        $this->postJson('/api/v1/orders', $body + ['discount_code' => 'flat-50'], $this->authHeaders())->assertCreated()
            ->assertJsonPath('data.total_amount', '50.00')->assertJsonPath('data.discount_amount', '50.00')->assertJsonPath('data.discount_code', 'FLAT-50');
    }

    public function test_the_catalog_goes_out_in_three_shapes(): void
    {
        $chat = $this->chat();
        $make = fn (string $sku, bool $synced) => $this->inTenant(fn () => Product::create(['name' => $sku, 'sku' => $sku, 'price' => 5, 'meta_synced_at' => $synced ? now() : null]));
        [$a, $b, $c] = [$make('A-1', true), $make('B-1', true), $make('C-1', false)];
        $send = fn (array $ids) => $this->postJson("/api/v1/conversations/{$chat->id}/send-catalog", ['body' => 'Have a look', 'footer' => 'Free delivery', 'product_ids' => $ids], $this->authHeaders());
        $last = fn () => collect(self::$sent)->where(0, 'out.sendInteractive')->last()[2];

        $send([])->assertCreated();
        $this->assertSame('catalog_message', $last()['type']);
        $this->assertSame('Free delivery', $last()['footer']['text']);
        $send([$a->id])->assertCreated();
        $this->assertSame('A-1', $last()['action']['product_retailer_id']);
        $send([$a->id, $b->id])->assertCreated();
        $this->assertCount(2, $last()['action']['sections'][0]['product_items']);
        $this->assertSame('Our products', $last()['header']['text']);
        $send([$a->id, $c->id])->assertUnprocessable();

        $this->business->update(['catalog_id' => null]);
        $send([])->assertUnprocessable();
    }
}
