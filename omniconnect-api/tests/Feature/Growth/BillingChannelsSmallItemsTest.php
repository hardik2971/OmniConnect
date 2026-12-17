<?php

namespace Tests\Feature\Growth;

use App\Events\Domain\InboundMessageReceived;
use App\Mail\InvoiceMail;
use App\Models\ChannelConnection;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\MessageTemplate;
use App\Models\Subscription;
use App\Models\SubscriptionPayment;
use App\Support\Tenant;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Core\CoreTestCase;

/** Billing contact + invoice search/resend, channel on/off + key replacement, template test send. */
class BillingChannelsSmallItemsTest extends CoreTestCase
{
    private const BOT = '123456789:AAEabcdefghijklmnopqrstuvwxyz012345';

    private const OTHER_BOT = '987654321:AAEabcdefghijklmnopqrstuvwxyz012345';

    /** @var array<int, array{url: string, data: array}> */
    private array $calls = [];

    private function fakeTelegram(): void
    {
        config(['app.url' => 'https://api.test']);
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(function ($r) {
            $url = strtok($r->url(), '?');
            $this->calls[] = ['url' => $url, 'data' => $r->data()];
            $bot = str_contains($url, '/bot987654321:') ? 987654321 : 123456789;

            return Http::response(str_ends_with($url, '/getMe')
                ? ['ok' => true, 'result' => ['id' => $bot, 'first_name' => 'Shop bot', 'username' => 'shop_bot']]
                : ['ok' => true, 'result' => ['message_id' => 7]]);
        });
    }

    private function payment(string $status = 'paid', string $plan = 'growth'): SubscriptionPayment
    {
        return Tenant::run($this->business->id, function () use ($status, $plan) {
            $sub = Subscription::create(['plan_name' => $plan, 'billing_cycle' => 'monthly', 'status' => 'active']);

            return SubscriptionPayment::create(['subscription_id' => $sub->id, 'amount' => 99900, 'currency' => 'INR', 'status' => $status, 'payment_date' => now()]);
        });
    }

    private function details(array $more = []): array
    {
        return $more + ['company_name' => 'Acme', 'address_line1' => '1 Road', 'city' => 'Pune', 'zip' => '411001', 'state' => 'MH', 'country' => 'India', 'tax_id' => '27ABCDE1234F1Z5'];
    }

    public function test_billing_email_and_phone_are_saved_validated_and_used_on_invoices(): void
    {
        $this->createTenant();
        $this->api()->putJson('/api/v1/billing/details', $this->details(['billing_email' => 'not-an-email', 'billing_phone' => 'call me']))
            ->assertStatus(422)->assertJsonValidationErrors(['billing_email', 'billing_phone']);
        $this->api()->putJson('/api/v1/billing/details', $this->details(['billing_email' => ' Accounts@Acme.test ', 'billing_phone' => '+91 98765 43210']))
            ->assertOk()->assertJsonPath('data.billing_email', 'accounts@acme.test')->assertJsonPath('data.billing_phone', '+91 98765 43210');
        $this->api()->getJson('/api/v1/billing/details')->assertJsonPath('data.billing_info.billing_email', 'accounts@acme.test');

        $p = $this->payment();
        $this->api()->getJson("/api/v1/subscriptions/payments/{$p->id}/invoice")->assertOk()
            ->assertJsonPath('data.customer.email', 'accounts@acme.test')->assertJsonPath('data.customer.phone', '+91 98765 43210');
    }

    public function test_invoices_can_be_searched_filtered_and_emailed_again(): void
    {
        $this->createTenant();
        $paid = $this->payment('paid', 'growth');
        $failed = $this->payment('failed', 'scale');

        $this->api()->getJson('/api/v1/subscriptions/payments?status=failed')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $failed->id);
        $this->api()->getJson('/api/v1/subscriptions/payments?status=open')->assertStatus(422);
        $number = $this->api()->getJson("/api/v1/subscriptions/payments/{$paid->id}/invoice")->json('data.invoice_number');
        $this->api()->getJson('/api/v1/subscriptions/payments?search='.$number)->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $paid->id);
        $this->api()->getJson('/api/v1/subscriptions/payments?search=scale')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $failed->id);

        Mail::fake();
        // No billing email yet: the owner gets it.
        $this->api()->postJson("/api/v1/subscriptions/payments/{$paid->id}/invoice/email")->assertOk()->assertJsonPath('data.sent_to', $this->owner->email);
        $this->api()->putJson('/api/v1/billing/details', $this->details(['billing_email' => 'accounts@acme.test']))->assertOk();
        $this->api()->postJson("/api/v1/subscriptions/payments/{$paid->id}/invoice/email")->assertOk()->assertJsonPath('data.sent_to', 'accounts@acme.test');
        Mail::assertSent(InvoiceMail::class, fn (InvoiceMail $m) => $m->hasTo('accounts@acme.test') && $m->invoiceNumber === $number);

        $this->api()->postJson("/api/v1/subscriptions/payments/{$failed->id}/invoice/email")->assertStatus(422);
        $this->api()->postJson("/api/v1/subscriptions/payments/{$paid->id}/invoice/email")->assertOk();
        $this->api()->postJson("/api/v1/subscriptions/payments/{$paid->id}/invoice/email")->assertStatus(429);
        Mail::assertSentCount(3);
    }

    public function test_a_switched_off_channel_keeps_messages_but_sends_and_automates_nothing(): void
    {
        $this->createTenant(connected: false);
        $this->fakeTelegram();
        $id = $this->api()->postJson('/api/v1/channels', ['type' => 'telegram', 'bot_token' => self::BOT])->assertCreated()
            ->assertJsonPath('data.is_enabled', true)
            ->assertJsonPath('data.webhook_url', 'https://api.test/api/v1/webhooks/channels/'.$this->lastId())
            ->json('data.id');
        $res = $this->api()->patchJson("/api/v1/channels/{$id}", ['is_enabled' => false])->assertOk()->assertJsonPath('data.is_enabled', false);
        $this->assertStringNotContainsString(self::BOT, $res->getContent());
        $this->assertSame('••••••••2345', $res->json('data.credentials.bot_token'));

        $c = ChannelConnection::withoutGlobalScopes()->findOrFail($id);
        Event::fake([InboundMessageReceived::class]);
        Tenant::set(null);
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/webhooks/channels/'.$c->id, ['message' => ['message_id' => 1, 'date' => now()->timestamp, 'text' => 'Hi',
            'chat' => ['id' => 42, 'type' => 'private'], 'from' => ['id' => 42, 'first_name' => 'Asha']]], ['X-Telegram-Bot-Api-Secret-Token' => $c->secret('secret')])->assertOk();
        $this->assertSame('Hi', Message::withoutGlobalScopes()->where('direction', 'inbound')->sole()->text, 'the message is still kept');
        Event::assertDispatched(InboundMessageReceived::class, fn ($e) => $e->automate === false);

        $chat = Conversation::withoutGlobalScopes()->where('channel', 'telegram')->sole();
        $sentBefore = count($this->calls);
        $this->api()->postJson("/api/v1/conversations/{$chat->id}/messages", ['type' => 'text', 'text' => 'Hello']);
        $this->assertSame($sentBefore, count($this->calls), 'nothing goes out on a switched-off channel');
        $this->assertSame('failed', Message::withoutGlobalScopes()->where('direction', 'outbound')->latest('created_at')->value('status'));
    }

    public function test_a_channel_bot_token_can_be_replaced_with_the_same_checks_as_connecting(): void
    {
        $this->createTenant(connected: false);
        $this->fakeTelegram();
        $id = $this->api()->postJson('/api/v1/channels', ['type' => 'telegram', 'bot_token' => self::BOT])->assertCreated()->json('data.id');
        $this->api()->patchJson("/api/v1/channels/{$id}", ['bot_token' => self::OTHER_BOT])->assertStatus(422);
        $this->api()->patchJson("/api/v1/channels/{$id}", ['bot_token' => 'nonsense'])->assertStatus(422);

        $new = '123456789:AAEzyxwvutsrqponmlkjihgfedcba9876';
        $this->calls = [];
        $this->api()->patchJson("/api/v1/channels/{$id}", ['bot_token' => $new, 'name' => 'Support bot'])->assertOk()
            ->assertJsonPath('data.name', 'Support bot')->assertJsonPath('data.credentials.bot_token', '••••••••9876');
        $hook = collect($this->calls)->first(fn ($x) => str_ends_with($x['url'], '/setWebhook'));
        $this->assertStringContainsString($new, $hook['url'], 'the webhook is registered again with the new token');
        $c = ChannelConnection::withoutGlobalScopes()->findOrFail($id);
        $this->assertSame($new, $c->secret('bot_token'));
        $this->assertSame($c->secret('secret'), $hook['data']['secret_token']);
    }

    public function test_an_approved_template_can_be_test_sent_with_sample_or_given_values(): void
    {
        $this->createTenant();
        $t = Tenant::run($this->business->id, fn () => MessageTemplate::create([
            'name' => 'order_update', 'language' => 'en', 'category' => 'UTILITY', 'status' => 'APPROVED',
            'components' => [['type' => 'BODY', 'text' => 'Hi {{1}}, order {{2}} shipped', 'example' => ['body_text' => [['Asha', '#1001']]]]],
        ]));
        $this->api()->postJson("/api/v1/message-templates/{$t->id}/test-send", ['phone' => '+91 98765 43210'])->assertOk()->assertJsonPath('data.to', '+919876543210');
        $sent = collect($this->graphCalls)->last(fn ($c) => str_ends_with($c['url'], '/messages'))['body'];
        $this->assertSame('919876543210', $sent['to']);
        $this->assertSame('order_update', $sent['template']['name']);
        $this->assertSame(['Asha', '#1001'], array_column($sent['template']['components'][0]['parameters'], 'text'));

        $this->api()->postJson("/api/v1/message-templates/{$t->id}/test-send", ['phone' => '919876543210', 'variables' => ['body' => ['Ravi', '#7']]])->assertOk();
        $sent = collect($this->graphCalls)->last(fn ($c) => str_ends_with($c['url'], '/messages'))['body'];
        $this->assertSame(['Ravi', '#7'], array_column($sent['template']['components'][0]['parameters'], 'text'));
        $this->assertSame(0, Message::withoutGlobalScopes()->count(), 'a test send is not an inbox message');

        $this->api()->postJson("/api/v1/message-templates/{$t->id}/test-send", ['phone' => '12'])->assertStatus(422);
        Tenant::run($this->business->id, fn () => $t->update(['status' => 'PENDING']));
        $this->api()->postJson("/api/v1/message-templates/{$t->id}/test-send", ['phone' => '919876543210'])->assertStatus(422);
    }

    private function lastId(): string
    {
        return (string) ChannelConnection::withoutGlobalScopes()->latest('created_at')->value('id');
    }
}
