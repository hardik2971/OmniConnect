<?php

namespace Tests\Feature\Growth\Commerce;

use App\Models\Conversation;
use App\Models\Order;
use App\Models\RazorpayPayment;
use App\Models\RazorpayPaymentRequest;
use App\Models\RazorpayWebhookEvent;
use App\Services\Payments\PaymentRequestException;
use App\Services\Payments\RazorpayPaymentRequestService;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Growth\GrowthTestCase;

class CommerceTest extends GrowthTestCase
{
    private const WEBHOOK_SECRET = 'whsec_test_123';

    protected function setUp(): void
    {
        parent::setUp();
        // A live trial: connecting a payment provider uses an integration slot (plan gate).
        $this->createTenant(['owner'], ['trial_ends_at' => now()->addDays(7)]);
    }

    private function fakeRazorpay(): void
    {
        Http::fake([
            'api.razorpay.com/v1/payments/qr_codes*' => Http::response([
                'id' => 'qr_TEST123', 'image_url' => 'https://rzp.io/qr/qr_TEST123.png', 'items' => [], 'count' => 0,
            ]),
            'api.razorpay.com/v1/payments*' => Http::response(['entity' => 'collection', 'count' => 0, 'items' => []]),
            'api.razorpay.com/v1/payment_links*' => Http::response([
                'id' => 'plink_TEST123', 'short_url' => 'https://rzp.io/i/AbCd123', 'status' => 'created',
            ]),
        ]);
    }

    private function connectRazorpay(): void
    {
        $this->fakeRazorpay();
        $this->postJson('/api/v1/connectors/razorpay/connect', [
            'key_id' => 'rzp_test_ABCdef123', 'key_secret' => 'secret_123456', 'webhook_secret' => self::WEBHOOK_SECRET,
        ], $this->authHeaders())->assertOk()->assertJsonPath('data.connected', true);
    }

    private function openConversation(): Conversation
    {
        $contact = $this->makeContact();
        $inbound = $this->makeInbound($contact, 'hi');

        return Conversation::withoutGlobalScopes()->find($inbound->conversation_id);
    }

    private function signedWebhook(array $body, ?string $secret = null, string $eventId = 'evt_1')
    {
        $raw = json_encode($body);
        $sig = hash_hmac('sha256', $raw, $secret ?? self::WEBHOOK_SECRET);

        return $this->call('POST', '/api/v1/connectors/razorpay/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_RAZORPAY_SIGNATURE' => $sig,
            'HTTP_X_RAZORPAY_EVENT_ID' => $eventId,
        ], $raw);
    }

    private function linkPaidEvent(RazorpayPaymentRequest $req): array
    {
        return [
            'event' => 'payment_link.paid',
            'payload' => [
                'payment_link' => ['entity' => [
                    'id' => $req->provider_id, 'reference_id' => $req->id, 'status' => 'paid',
                    'notes' => ['payment_request_id' => $req->id],
                ]],
                'payment' => ['entity' => [
                    'id' => 'pay_TEST999', 'amount' => $req->amount_paise, 'currency' => 'INR', 'status' => 'captured',
                    'method' => 'upi', 'vpa' => 'cust@upi', 'created_at' => now()->timestamp,
                    'notes' => ['payment_request_id' => $req->id],
                ]],
            ],
        ];
    }

    public function test_product_crud(): void
    {
        $h = $this->authHeaders();
        $id = $this->postJson('/api/v1/products', [
            'name' => '  Blue   Shirt ', 'sku' => 'SH-1', 'price' => 499.5, 'currency' => 'inr',
        ], $h)->assertCreated()->assertJsonPath('data.name', 'Blue Shirt')->assertJsonPath('data.currency', 'INR')->json('data.id');

        $this->getJson('/api/v1/products?search=SH-1', $h)->assertOk()->assertJsonCount(1, 'data');
        $this->patchJson("/api/v1/products/{$id}", ['availability' => 'out_of_stock'], $h)
            ->assertOk()->assertJsonPath('data.availability', 'out_of_stock');
        $this->getJson("/api/v1/products/{$id}", $h)->assertOk()->assertJsonPath('data.sku', 'SH-1');
        $this->postJson('/api/v1/products', ['name' => '   '], $h)->assertStatus(422);
        $this->deleteJson("/api/v1/products/{$id}", [], $h)->assertOk();
        $this->getJson("/api/v1/products/{$id}", $h)->assertNotFound();

        // Tenant isolation: another business cannot see this one's products.
        $other = $this->postJson('/api/v1/products', ['name' => 'Mine'], $h)->json('data.id');
        [, , $token2] = $this->createTenant();
        $this->app['auth']->forgetGuards(); // Sanctum memoises the first user across requests in one test.
        $this->getJson("/api/v1/products/{$other}", $this->authHeaders($token2))->assertNotFound();
    }

    public function test_order_status_change_notifies_customer(): void
    {
        $h = $this->authHeaders();
        $conversation = $this->openConversation();
        $order = $this->inTenant(fn () => Order::create([
            'conversation_id' => $conversation->id, 'contact_id' => $conversation->contact_id,
            'contact_name' => 'Asha', 'total_amount' => 250, 'currency' => 'INR', 'ordered_at' => now(),
        ]));

        $this->putJson('/api/v1/order-automations/settings', ['order_processing_enabled' => true], $h)
            ->assertOk()->assertJsonPath('data.order_processing_enabled', true);

        $this->patchJson("/api/v1/orders/{$order->id}/status", ['status' => 'processing'], $h)
            ->assertOk()->assertJsonPath('data.status', 'processing');
        $texts = array_values(array_filter(self::$sent, fn ($s) => $s[0] === 'out.sendText'));
        $this->assertCount(1, $texts);
        $this->assertSame($conversation->id, $texts[0][1]);
        $this->assertStringContainsString($order->reference(), $texts[0][2]);

        // Same status again → no duplicate notification; disabled event → nothing.
        $this->patchJson("/api/v1/orders/{$order->id}/status", ['status' => 'processing'], $h)->assertOk();
        $this->patchJson("/api/v1/orders/{$order->id}/status", ['status' => 'completed'], $h)->assertOk();
        $this->assertCount(1, array_filter(self::$sent, fn ($s) => $s[0] === 'out.sendText'));

        $this->patchJson("/api/v1/orders/{$order->id}/status", ['status' => 'shipped'], $h)->assertStatus(422);
        $this->getJson('/api/v1/orders?status=completed', $h)->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_razorpay_connect_and_payment_request_is_sent_on_whatsapp(): void
    {
        $h = $this->authHeaders();
        $this->postJson('/api/v1/connectors/razorpay/connect', ['key_id' => 'bad', 'key_secret' => 'x', 'webhook_secret' => 'y'], $h)
            ->assertStatus(422);
        $this->connectRazorpay();
        $this->getJson('/api/v1/connectors/razorpay/status', $h)->assertOk()->assertJsonPath('data.connected', true);
        $this->getJson('/api/v1/connectors/razorpay/setup', $h)->assertOk()
            ->assertJsonPath('data.webhook_url', rtrim(config('app.url'), '/').'/api/v1/connectors/razorpay/webhook');
        Http::assertSent(fn ($r) => str_contains($r->url(), '/v1/payments') && $r->hasHeader('Authorization'));

        $conversation = $this->openConversation();
        $res = $this->postJson('/api/v1/payments/razorpay/requests', [
            'kind' => 'payment_link', 'amount' => 149.5, 'description' => 'Consultation fee',
            'conversation_id' => $conversation->id, 'send' => true,
        ], $h)->assertCreated()->assertJsonPath('data.provider_id', 'plink_TEST123');

        Http::assertSent(fn ($r) => str_contains($r->url(), '/v1/payment_links') && $r['amount'] === 14950
            && $r['notes']['payment_request_id'] === $res->json('data.id'));
        $texts = array_values(array_filter(self::$sent, fn ($s) => $s[0] === 'out.sendText'));
        $this->assertCount(1, $texts);
        $this->assertSame($conversation->id, $texts[0][1]);
        $this->assertStringContainsString('https://rzp.io/i/AbCd123', $texts[0][2]);
        $this->assertNotNull(RazorpayPaymentRequest::withoutGlobalScopes()->find($res->json('data.id'))->message_id);

        // QR codes go out as an image with a caption.
        $this->postJson('/api/v1/payments/razorpay/requests', [
            'kind' => 'qr_code', 'amount' => 10, 'description' => 'Tea', 'conversation_id' => $conversation->id, 'send' => true,
        ], $h)->assertCreated();
        $media = array_values(array_filter(self::$sent, fn ($s) => $s[0] === 'wa.sendMedia'));
        $this->assertCount(1, $media);
        $this->assertSame('image', $media[0][2]);
        $this->assertSame('https://rzp.io/qr/qr_TEST123.png', $media[0][3]);

        $this->getJson('/api/v1/payments/razorpay/requests', $h)->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/v1/payments/razorpay/summary', $h)->assertOk();
    }

    public function test_create_for_conversation_interface(): void
    {
        $this->connectRazorpay();
        $conversation = $this->openConversation();
        $svc = app(RazorpayPaymentRequestService::class);

        $request = $svc->createForConversation($conversation, ['kind' => 'payment_link', 'amount' => 99, 'description' => 'Rule payment']);
        $this->assertInstanceOf(RazorpayPaymentRequest::class, $request);
        $this->assertSame('rule', $request->source);
        $this->assertSame(9900, $request->amount_paise);
        $this->assertNotNull($request->message_id);

        $this->expectException(PaymentRequestException::class);
        $svc->createForConversation($conversation, ['kind' => 'payment_link', 'amount' => 0]);
    }

    public function test_razorpay_webhook_marks_paid_and_is_idempotent(): void
    {
        $h = $this->authHeaders();
        $this->connectRazorpay();
        $conversation = $this->openConversation();
        $order = $this->inTenant(fn () => Order::create([
            'conversation_id' => $conversation->id, 'contact_id' => $conversation->contact_id,
            'contact_name' => 'Asha', 'total_amount' => 300, 'currency' => 'INR', 'ordered_at' => now(),
        ]));
        $this->postJson("/api/v1/orders/{$order->id}/payment-request", ['kind' => 'payment_link'], $h)->assertOk();
        $order->refresh();
        $req = RazorpayPaymentRequest::withoutGlobalScopes()->find($order->payment_request_id);
        $this->assertSame(30000, $req->amount_paise);
        $this->assertSame($order->id, $req->order_id);

        $event = $this->linkPaidEvent($req);
        $this->signedWebhook($event)->assertOk()->assertJsonPath('data.status', 'accepted');

        $req->refresh();
        $this->assertSame('paid', $req->status);
        $this->assertSame(1, $req->payments_count);
        $this->assertSame(30000, (int) $req->amount_received_paise);
        $this->assertSame(1, RazorpayPayment::withoutGlobalScopes()->where('razorpay_payment_id', 'pay_TEST999')->count());
        $this->assertSame('processed', RazorpayWebhookEvent::where('event_id', 'evt_1')->value('status'));
        $order->refresh();
        $this->assertSame('paid', $order->payment_status);
        $this->assertSame('pay_TEST999', $order->payment_reference);

        // Replay: same event id → duplicate; new event id for the same payment → still one payment row.
        $this->signedWebhook($event)->assertOk()->assertJsonPath('data.status', 'duplicate');
        $this->signedWebhook($event, null, 'evt_2')->assertOk()->assertJsonPath('data.status', 'accepted');
        $this->assertSame(1, RazorpayPayment::withoutGlobalScopes()->count());
        $this->assertSame(1, $req->fresh()->payments_count);

        $this->getJson('/api/v1/payments/razorpay/transactions', $h)->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_razorpay_webhook_rejects_invalid_signature(): void
    {
        $this->connectRazorpay();
        $conversation = $this->openConversation();
        $res = $this->postJson('/api/v1/payments/razorpay/requests', [
            'kind' => 'payment_link', 'amount' => 50, 'description' => 'x', 'conversation_id' => $conversation->id,
        ], $this->authHeaders())->assertCreated();
        $req = RazorpayPaymentRequest::withoutGlobalScopes()->find($res->json('data.id'));

        $this->signedWebhook($this->linkPaidEvent($req), 'wrong-secret')->assertStatus(401);
        $this->call('POST', '/api/v1/connectors/razorpay/webhook', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], json_encode($this->linkPaidEvent($req)))
            ->assertStatus(401);

        $this->assertSame('active', $req->fresh()->status);
        $this->assertSame(0, RazorpayPayment::withoutGlobalScopes()->count());
        $this->assertSame(0, RazorpayWebhookEvent::count());
    }

    public function test_inbound_catalog_order_message_creates_order(): void
    {
        \Illuminate\Support\Facades\Event::fake([\App\Events\Domain\InboundMessageReceived::class]);
        \Illuminate\Support\Facades\Event::assertListening(\App\Events\Domain\InboundMessageReceived::class, \App\Listeners\Commerce\HandleCatalogInbound::class);

        $this->postJson('/api/v1/products', ['name' => 'Green Tea', 'sku' => 'TEA-1', 'price' => 120], $this->authHeaders())->assertCreated();
        $contact = $this->makeContact('919800000077', ['name' => 'Ravi']);
        $hello = $this->makeInbound($contact, 'hi');
        $message = $this->inTenant(fn () => \App\Models\Message::create([
            'conversation_id' => $hello->conversation_id, 'wamid' => 'wamid.order.1', 'direction' => 'inbound',
            'type' => 'order', 'sender_type' => 'contact', 'status' => 'received',
            'payload' => ['order' => ['catalog_id' => 'cat_1', 'text' => 'asap', 'product_items' => [
                ['product_retailer_id' => 'TEA-1', 'quantity' => 2, 'item_price' => 120, 'currency' => 'INR'],
            ]]],
        ]));

        $listener = new \App\Listeners\Commerce\HandleCatalogInbound;
        $listener->handle(new \App\Events\Domain\InboundMessageReceived($message));
        $listener->handle(new \App\Events\Domain\InboundMessageReceived($message)); // redelivery is idempotent

        $order = Order::withoutGlobalScopes()->where('wamid', 'wamid.order.1')->firstOrFail();
        $this->assertSame(1, Order::withoutGlobalScopes()->count());
        $this->assertEquals(240, (float) $order->total_amount);
        $this->assertSame('Ravi', $order->contact_name);
        $this->assertSame('Green Tea', $order->items()->first()->name);
        $placed = array_filter(self::$sent, fn ($s) => $s[0] === 'out.sendText' && str_contains($s[2], $order->reference()));
        $this->assertNotEmpty($placed);
        $this->getJson("/api/v1/orders/{$order->id}", $this->authHeaders())->assertOk()->assertJsonPath('data.id', $order->id);
    }
}
