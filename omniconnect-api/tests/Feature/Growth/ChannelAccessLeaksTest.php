<?php

namespace Tests\Feature\Growth;

use App\Events\Realtime\CallUpdated;
use App\Events\Realtime\ConversationUpdated;
use App\Events\Realtime\MessageCreated;
use App\Events\Realtime\MessageStatusChanged;
use App\Events\Realtime\NotificationCreated;
use App\Models\BusinessUser;
use App\Models\Call;
use App\Models\ChannelConnection;
use App\Models\ChannelIdentity;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\CreemPaymentRequest;
use App\Models\Message;
use App\Models\RazorpayPaymentRequest;
use App\Models\User;
use App\Services\Notifications\NotificationService;
use App\Support\Tenant;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\Feature\Core\CoreTestCase;

/** Teammates limited to some channels: live updates, payment links, calls and the contact timeline leak nothing from other channels. */
class ChannelAccessLeaksTest extends CoreTestCase
{
    private ChannelConnection $telegram;

    private Conversation $wa;

    private Conversation $tg;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createTenant();
        Http::fake([
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 9]]),
            'graph.facebook.com/*' => Http::response(['messaging_product' => 'whatsapp', 'messages' => [['id' => 'wamid.OUT1']]]),
            '*' => Http::response([], 500),
        ]);
        Tenant::run($this->business->id, function () {
            $this->telegram = ChannelConnection::create(['type' => 'telegram', 'name' => 'Shop bot', 'external_id' => '111', 'credentials' => ['bot_token' => '123456789:AAEabcdefghijklmnopqrstuvwxyz012345'], 'status' => 'connected']);
            $this->wa = $this->chat('Wanda', 'whatsapp', '919800000001');
            $this->tg = $this->chat('Tara', 'telegram', null, $this->telegram);
        });
    }

    private function chat(string $name, string $channel, ?string $waId = null, ?ChannelConnection $via = null): Conversation
    {
        $contact = Contact::create(['name' => $name, 'wa_id' => $waId]);
        if ($via) {
            ChannelIdentity::create(['channel_connection_id' => $via->id, 'contact_id' => $contact->id, 'external_id' => (string) random_int(1000, 99999), 'last_seen_at' => now()]);
        }
        $c = Conversation::create(['contact_id' => $contact->id, 'channel' => $channel, 'status' => 'open', 'last_message_at' => now(), 'last_inbound_at' => now(),
            'window_expires_at' => now()->addDay(), 'unread_count' => 1, 'is_bot_active' => false]);
        Message::create(['conversation_id' => $c->id, 'direction' => 'inbound', 'type' => 'text', 'text' => 'Secret from '.$name, 'sender_type' => 'contact', 'status' => 'received']);

        return $c;
    }

    private function member(array $roles, ?array $access): string
    {
        $user = User::create(['name' => 'Agent '.uniqid(), 'email' => uniqid('a').'@example.com', 'password' => 'Password123', 'is_email_verified' => true]);
        BusinessUser::create(['business_id' => $this->business->id, 'user_id' => $user->id, 'roles' => $roles, 'channel_access' => $access, 'accepted_at' => now(), 'is_active' => true]);
        $t = $user->createToken('test');
        $t->accessToken->forceFill(['business_id' => $this->business->id])->save();

        return $t->plainTextToken;
    }

    private function as(string $token): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json']);
    }

    public function test_live_updates_on_the_workspace_channel_carry_ids_but_no_chat_content(): void
    {
        Event::fake([MessageCreated::class, ConversationUpdated::class, MessageStatusChanged::class]);

        $this->api()->postJson("/api/v1/conversations/{$this->wa->id}/messages", ['type' => 'text', 'text' => 'Top secret reply'])->assertSuccessful();

        Event::assertDispatched(MessageCreated::class, function (MessageCreated $e) {
            $out = $e->broadcastWith();
            $this->assertSame($this->wa->id, $out['conversation_id']);
            $this->assertNotEmpty($out['message_id']);
            $this->assertSame(['conversation_id', 'message_id'], array_keys($out));
            $this->assertStringNotContainsString('Top secret', json_encode($out));

            return true;
        });
        Event::assertDispatched(ConversationUpdated::class, function (ConversationUpdated $e) {
            $this->assertSame(['id' => $this->wa->id], $e->broadcastWith());

            return true;
        });

        // Reaction / pin updates: the formatted message stays off the channel.
        $status = new MessageStatusChanged($this->business->id, ['conversation_id' => $this->wa->id, 'message_id' => 'm1', 'reactions' => [['emoji' => 'x']],
            'message' => ['id' => 'm1', 'text' => 'Top secret reply']]);
        $this->assertSame(['conversation_id' => $this->wa->id, 'message_id' => 'm1'], $status->broadcastWith());
        $ticks = new MessageStatusChanged($this->business->id, ['conversation_id' => $this->wa->id, 'message_id' => 'm1', 'status' => 'read']);
        $this->assertSame('read', $ticks->broadcastWith()['status']);

        // Groups keep their id so the group view refetches.
        $group = new MessageCreated($this->business->id, ['group_id' => 'g1', 'message' => ['id' => 'm2', 'text' => 'Group secret']]);
        $this->assertSame(['group_id' => 'g1', 'message_id' => 'm2'], $group->broadcastWith());
    }

    public function test_payment_links_cannot_be_sent_into_a_chat_on_another_channel(): void
    {
        $token = $this->member(['automation_manager'], [$this->telegram->id]);
        [$rzp, $creem] = Tenant::run($this->business->id, fn () => [
            RazorpayPaymentRequest::create(['kind' => 'qr_code', 'status' => 'active', 'usage' => 'multiple_use', 'description' => 'Tea', 'source' => 'manual', 'currency' => 'INR']),
            CreemPaymentRequest::create(['kind' => 'payment_link', 'status' => 'active', 'usage' => 'single_use', 'description' => 'Tea', 'source' => 'manual', 'currency' => 'USD', 'checkout_url' => 'https://pay.example.test/x']),
        ]);
        $api = $this->as($token);

        foreach (['razorpay' => $rzp->id, 'creem' => $creem->id] as $provider => $id) {
            $api->postJson("/api/v1/payments/{$provider}/requests/{$id}/send", ['conversation_id' => $this->wa->id])->assertNotFound();
            // By contact: the WhatsApp chat is not theirs, so there is no chat to send into.
            $api->postJson("/api/v1/payments/{$provider}/requests/{$id}/send", ['contact_id' => $this->wa->contact_id])->assertStatus(400);
            $api->postJson("/api/v1/payments/{$provider}/requests", ['kind' => 'payment_link', 'amount' => 10, 'description' => 'Tea', 'conversation_id' => $this->wa->id, 'send' => true])
                ->assertNotFound();
        }
        $this->assertSame(0, Message::withoutGlobalScopes()->where('conversation_id', $this->wa->id)->where('direction', 'outbound')->count());
    }

    public function test_calls_of_chats_on_other_channels_are_hidden(): void
    {
        $call = Tenant::run($this->business->id, fn () => Call::create(['conversation_id' => $this->wa->id, 'contact_id' => $this->wa->contact_id,
            'direction' => 'incoming', 'status' => 'completed', 'started_at' => now()]));

        $limited = $this->as($this->member(['operator'], [$this->telegram->id]));
        $limited->getJson("/api/v1/calling/calls?conversation_id={$this->wa->id}")->assertNotFound();
        $limited->getJson('/api/v1/calling/calls')->assertOk()->assertJsonCount(0, 'data');
        $limited->getJson("/api/v1/calling/calls/{$call->id}")->assertNotFound();

        $whatsapp = $this->as($this->member(['operator'], ['whatsapp']));
        $whatsapp->getJson("/api/v1/calling/calls?conversation_id={$this->wa->id}")->assertOk()->assertJsonCount(1, 'data');
        $whatsapp->getJson("/api/v1/calling/calls/{$call->id}")->assertOk();
    }

    public function test_contact_timeline_only_shows_chat_events_of_allowed_channels(): void
    {
        $contact = Tenant::run($this->business->id, function () {
            $contact = $this->tg->contact;
            // The Telegram customer also has a WhatsApp chat.
            $wa = Conversation::create(['contact_id' => $contact->id, 'channel' => 'whatsapp', 'status' => 'open', 'last_message_at' => now(), 'is_bot_active' => false]);
            Message::create(['conversation_id' => $wa->id, 'direction' => 'outbound', 'type' => 'system', 'sender_type' => 'system', 'status' => 'sent',
                'payload' => ['activity' => ['kind' => 'assign', 'to' => 'WhatsApp desk'], 'by' => 'Owner']]);
            Message::create(['conversation_id' => $this->tg->id, 'direction' => 'outbound', 'type' => 'system', 'sender_type' => 'system', 'status' => 'sent',
                'payload' => ['activity' => ['kind' => 'assign', 'to' => 'Telegram desk'], 'by' => 'Owner']]);

            return $contact;
        });

        $titles = fn ($res) => collect($res->json('data.items'))->where('type', 'chat')->pluck('title')->all();

        $limited = $this->as($this->member(['operator'], [$this->telegram->id]))->getJson("/api/v1/contacts/{$contact->id}/activity")->assertOk();
        $this->assertSame(['Chat assigned to Telegram desk'], $titles($limited));

        $everyone = $this->as($this->token)->getJson("/api/v1/contacts/{$contact->id}/activity")->assertOk();
        $this->assertEqualsCanonicalizing(['Chat assigned to Telegram desk', 'Chat assigned to WhatsApp desk'], $titles($everyone));
    }

    /** @return array{0: User, 1: string} */
    private function memberWithUser(array $roles, ?array $access): array
    {
        $token = $this->member($roles, $access);
        $user = PersonalAccessToken::findToken($token)->tokenable;

        return [$user, $token];
    }

    /** @return string[] channel names an event goes out on */
    private static function channels(object $e): array
    {
        return array_map(fn ($c) => $c->name, $e->broadcastOn());
    }

    public function test_notifications_for_one_member_go_to_their_own_channel_only(): void
    {
        Event::fake([NotificationCreated::class]);
        Tenant::run($this->business->id, fn () => app(NotificationService::class)
            ->notify($this->business->id, [$this->owner->id], 'conversation', 'New message from Wanda', 'Top secret preview', ['conversation_id' => $this->wa->id]));

        Event::assertDispatched(NotificationCreated::class, function (NotificationCreated $e) {
            $this->assertSame(['private-user.'.$this->owner->id], self::channels($e));
            $this->assertSame('New message from Wanda', $e->broadcastWith()['title']);

            return true;
        });

        // Meant for everyone: the workspace channel, ids only.
        $all = new NotificationCreated($this->business->id, ['id' => 'n1', 'user_id' => null, 'title' => 'Workspace news', 'body' => 'Secret body']);
        $this->assertSame(['private-business.'.$this->business->id], self::channels($all));
        $this->assertSame(['id' => 'n1', 'user_id' => null], $all->broadcastWith());
    }

    public function test_call_updates_reach_only_members_who_may_open_the_chat(): void
    {
        [$waUser] = $this->memberWithUser(['operator'], ['whatsapp']);
        [$tgUser] = $this->memberWithUser(['operator'], [$this->telegram->id]);
        Tenant::run($this->business->id, fn () => $this->business->update(['calling_enabled' => true]));
        Event::fake([CallUpdated::class, NotificationCreated::class]);

        $this->api()->postJson('/api/v1/calling/_simulate/incoming', ['contact_id' => $this->wa->contact_id])->assertCreated();

        $sent = Event::dispatched(CallUpdated::class);
        $this->assertNotEmpty($sent);
        foreach ($sent as [$e]) {
            $channels = self::channels($e);
            $this->assertNotContains('private-business.'.$this->business->id, $channels, 'call rows stay off the workspace channel');
            $this->assertContains('private-user.'.$this->owner->id, $channels);
            $this->assertContains('private-user.'.$waUser->id, $channels);
            $this->assertNotContains('private-user.'.$tgUser->id, $channels);
            $this->assertSame('Wanda', $e->broadcastWith()['call']['contact']['name'] ?? null);
        }

        // Call-permission replies carry ids and status only.
        $permission = new CallUpdated($this->business->id, ['type' => 'permission', 'contact_id' => 'c1', 'response' => 'accept', 'expires_at' => null]);
        $this->assertSame(['private-business.'.$this->business->id], self::channels($permission));
        $this->assertSame(['type' => 'permission', 'contact_id' => 'c1', 'response' => 'accept'], $permission->broadcastWith());
    }

    public function test_call_actions_on_chats_of_other_channels_read_as_not_found(): void
    {
        Tenant::run($this->business->id, fn () => $this->business->update(['calling_enabled' => true]));
        $ringing = fn () => Tenant::run($this->business->id, fn () => Call::create(['conversation_id' => $this->wa->id, 'contact_id' => $this->wa->contact_id,
            'direction' => 'incoming', 'status' => 'ringing', 'started_at' => now()]));
        $call = $ringing();

        $limited = $this->as($this->member(['operator'], [$this->telegram->id]));
        $limited->postJson("/api/v1/calling/calls/{$call->id}/answer", ['sdp' => "v=0\r\n"])->assertNotFound();
        $limited->postJson("/api/v1/calling/calls/{$call->id}/end")->assertNotFound();
        $limited->postJson("/api/v1/calling/calls/{$call->id}/recording", ['customer' => UploadedFile::fake()->create('c.webm', 1, 'audio/webm')])->assertNotFound();
        $limited->postJson('/api/v1/calling/initiate', ['contact_id' => $this->wa->contact_id])->assertNotFound();
        $limited->postJson('/api/v1/calling/initiate', ['phone' => '+919800000099'])->assertNotFound();
        $this->assertSame('ringing', $call->fresh()->status);

        $allowed = $this->as($this->member(['operator'], ['whatsapp']));
        $allowed->postJson("/api/v1/calling/calls/{$call->id}/end")->assertOk();
        $this->assertNotSame('ringing', $call->fresh()->status);
    }
}
