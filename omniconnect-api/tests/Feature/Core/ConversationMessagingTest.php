<?php

namespace Tests\Feature\Core;

use App\Events\Domain\InboundMessageReceived;
use App\Events\Domain\MessageStatusUpdated;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Notification;
use App\Support\Tenant;
use Illuminate\Support\Facades\Event;

class ConversationMessagingTest extends CoreTestCase
{
    public function test_webhook_verification_handshake(): void
    {
        $this->get('/api/v1/webhooks/whatsapp?hub.mode=subscribe&hub.verify_token=verify-me&hub.challenge=12345')->assertOk()->assertSee('12345');
        $this->getJson('/api/v1/webhooks/whatsapp?hub.mode=subscribe&hub.verify_token=wrong&hub.challenge=1')->assertForbidden();
    }

    public function test_webhook_rejects_bad_signature(): void
    {
        $this->createTenant();
        $this->call('POST', '/api/v1/webhooks/whatsapp', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256=bad',
        ], json_encode($this->inboundPayload('919876543210', 'wamid.IN1', ['type' => 'text', 'text' => ['body' => 'hi']])))->assertStatus(401);
        $this->assertSame(0, Message::withoutGlobalScopes()->count());
    }

    public function test_inbound_message_reply_and_status_flow(): void
    {
        $this->createTenant();
        Event::fake([InboundMessageReceived::class, MessageStatusUpdated::class]);

        // 1) Customer writes in.
        $this->webhook($this->inboundPayload('919876543210', 'wamid.IN1', ['type' => 'text', 'text' => ['body' => 'Hello there']]))->assertOk();
        // Duplicate delivery is ignored.
        $this->webhook($this->inboundPayload('919876543210', 'wamid.IN1', ['type' => 'text', 'text' => ['body' => 'Hello there']]))->assertOk();

        Tenant::set($this->business->id);
        $conversation = Conversation::firstOrFail();
        $this->assertSame(1, Message::where('direction', 'inbound')->count());
        $this->assertSame(1, (int) $conversation->unread_count);
        $this->assertTrue($conversation->isWindowOpen());
        $this->assertSame('Asha', $conversation->contact->name);
        $this->assertTrue(Notification::exists());
        Tenant::set(null);
        Event::assertDispatched(InboundMessageReceived::class, fn ($e) => $e->message->wamid === 'wamid.IN1');

        $this->api()->getJson('/api/v1/conversations/summary')->assertOk()->assertJsonPath('data.unread', 1);
        $this->api()->getJson('/api/v1/conversations')->assertOk()->assertJsonPath('data.0.last_message.text', 'Hello there')
            ->assertJsonPath('data.0.window_state', 'open');
        $this->api()->getJson("/api/v1/conversations/{$conversation->id}/messages")->assertOk()
            ->assertJsonPath('data.0.direction', 'in')->assertJsonPath('data.0.text', 'Hello there');

        // 2) Agent replies (idempotent by client_message_id).
        $send = $this->api()->postJson("/api/v1/conversations/{$conversation->id}/messages", ['type' => 'text', 'text' => 'Hi Asha!', 'client_message_id' => 'c-1']);
        $send->assertCreated()->assertJsonPath('data.status', 'sent')->assertJsonPath('data.direction', 'out');
        $wamid = $send->json('data.wamid');
        $this->assertStringStartsWith('wamid.OUT', $wamid);
        $again = $this->api()->postJson("/api/v1/conversations/{$conversation->id}/messages", ['type' => 'text', 'text' => 'Hi Asha!', 'client_message_id' => 'c-1']);
        $this->assertSame($send->json('data.id'), $again->json('data.id'));
        $sent = collect($this->graphCalls)->first(fn ($c) => str_ends_with($c['url'], '/111222333/messages') && ($c['body']['type'] ?? null) === 'text');
        $this->assertSame('919876543210', $sent['body']['to']);
        $this->assertSame('Hi Asha!', $sent['body']['text']['body']);

        // Reply claims the chat for the agent.
        $this->api()->getJson("/api/v1/conversations/{$conversation->id}")->assertJsonPath('data.assignee_id', $this->owner->id);

        // 3) Statuses: forward-only.
        $this->webhook($this->statusPayload($wamid, 'read'))->assertOk();
        $this->webhook($this->statusPayload($wamid, 'delivered'))->assertOk();
        Tenant::set($this->business->id);
        $msg = Message::where('wamid', $wamid)->firstOrFail();
        $this->assertSame('read', $msg->status);
        $this->assertNotNull($msg->read_at);
        Tenant::set(null);
        Event::assertDispatchedTimes(MessageStatusUpdated::class, 1);

        // 4) Read clears the unread badge.
        $this->api()->postJson("/api/v1/conversations/{$conversation->id}/read")->assertOk()->assertJsonPath('data.unread_count', 0);
    }

    public function test_free_form_send_is_refused_outside_the_window_and_when_not_connected(): void
    {
        $this->createTenant();
        $contact = $this->api()->postJson('/api/v1/contacts', ['name' => 'Cold', 'contact_no' => '9876500009'])->json('data.id');
        $conv = $this->api()->postJson('/api/v1/conversations', ['contact_id' => $contact])->assertCreated()->json('data.id');

        $this->api()->postJson("/api/v1/conversations/{$conv}/messages", ['type' => 'text', 'text' => 'hello'])
            ->assertStatus(400)->assertJsonPath('meta_code', 131047);

        $this->business->update(['access_token' => null, 'phone_number_id' => null]);
        $this->api()->postJson("/api/v1/conversations/{$conv}/messages", ['type' => 'text', 'text' => 'hello'])->assertStatus(409);
    }

    public function test_failed_status_and_template_status_update(): void
    {
        $this->createTenant();
        $this->webhook($this->inboundPayload('919876543210', 'wamid.IN9', ['type' => 'text', 'text' => ['body' => 'hey']]))->assertOk();
        Tenant::set($this->business->id);
        $conversation = Conversation::firstOrFail();
        Tenant::set(null);
        $wamid = $this->api()->postJson("/api/v1/conversations/{$conversation->id}/messages", ['type' => 'text', 'text' => 'yo'])->json('data.wamid');

        $payload = $this->statusPayload($wamid, 'failed');
        $payload['entry'][0]['changes'][0]['value']['statuses'][0]['errors'] = [['code' => 131026, 'title' => 'Message undeliverable']];
        $this->webhook($payload)->assertOk();
        $items = collect($this->api()->getJson("/api/v1/conversations/{$conversation->id}/messages")->assertOk()->json('data'));
        $failed = $items->firstWhere('wamid', $wamid);
        $this->assertSame('failed', $failed['status']);
        $this->assertSame('131026', $failed['error']['code']);
    }
}
