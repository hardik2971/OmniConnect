<?php

namespace Tests\Feature\Growth;

use App\Models\BusinessUser;
use App\Models\ChannelConnection;
use App\Models\ChannelIdentity;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\ConversationNote;
use App\Models\Message;
use App\Models\User;
use App\Services\AI\CopilotContext;
use App\Services\Inbox\ChannelAccess;
use App\Services\Settings\InboxSettingsService;
use App\Support\Tenant;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Core\CoreTestCase;

/** Limiting a teammate to some channels: inbox lists, counts, opening, sending, notes, assignment and team settings. */
class ChannelAccessTest extends CoreTestCase
{
    private ChannelConnection $telegram;

    private ChannelConnection $otherTelegram;

    private Conversation $wa;

    private Conversation $tg;

    private Conversation $tgOther;

    private Conversation $web;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createTenant();
        Http::fake([
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 9]]),
            'graph.facebook.com/*' => Http::response(['messaging_product' => 'whatsapp', 'messages' => [['id' => 'wamid.OUT1']]]),
        ]);
        Tenant::run($this->business->id, function () {
            $this->telegram = ChannelConnection::create(['type' => 'telegram', 'name' => 'Shop bot', 'external_id' => '111', 'credentials' => ['bot_token' => '123456789:AAEabcdefghijklmnopqrstuvwxyz012345'], 'status' => 'connected']);
            $this->otherTelegram = ChannelConnection::create(['type' => 'telegram', 'name' => 'Support bot', 'external_id' => '222', 'credentials' => ['bot_token' => '987654321:AAEabcdefghijklmnopqrstuvwxyz012345'], 'status' => 'connected']);
            $this->wa = $this->chat('Wanda', 'whatsapp', '919800000001');
            $this->tg = $this->chat('Tara', 'telegram', null, $this->telegram);
            $this->tgOther = $this->chat('Theo', 'telegram', null, $this->otherTelegram);
            $this->web = $this->chat('Willa', 'webchat');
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
        Message::create(['conversation_id' => $c->id, 'direction' => 'inbound', 'type' => 'text', 'text' => 'Hi from '.$name, 'sender_type' => 'contact', 'status' => 'received']);

        return $c;
    }

    /** @return array{0: User, 1: string} */
    private function member(array $roles, ?array $access, ?string $businessId = null): array
    {
        $user = User::create(['name' => 'Agent '.uniqid(), 'email' => uniqid('a').'@example.com', 'password' => 'Password123', 'is_email_verified' => true]);
        $businessId ??= $this->business->id;
        BusinessUser::create(['business_id' => $businessId, 'user_id' => $user->id, 'roles' => $roles, 'channel_access' => $access, 'accepted_at' => now(), 'is_active' => true]);
        $t = $user->createToken('test');
        $t->accessToken->forceFill(['business_id' => $businessId])->save();

        return [$user, $t->plainTextToken];
    }

    private function as(string $token): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json']);
    }

    private function ids($response): array
    {
        return collect($response->json('data'))->pluck('id')->sort()->values()->all();
    }

    public function test_limited_operator_only_lists_and_counts_allowed_channels(): void
    {
        [, $token] = $this->member(['operator'], ['whatsapp', $this->telegram->id]);

        $list = $this->as($token)->getJson('/api/v1/conversations')->assertOk();
        $this->assertSame(collect([$this->wa->id, $this->tg->id])->sort()->values()->all(), $this->ids($list));

        $this->as($token)->getJson('/api/v1/conversations?search=Theo')->assertOk()->assertJsonCount(0, 'data');
        $this->as($token)->getJson('/api/v1/conversations/summary')->assertOk()
            ->assertJsonPath('data.all', 2)->assertJsonPath('data.unread', 2)
            ->assertJsonPath('data.channels.telegram.total', 1)->assertJsonPath('data.channels.webchat.total', 0);
    }

    public function test_limited_operator_cannot_open_send_note_or_assign_on_other_channels(): void
    {
        [$user, $token] = $this->member(['operator'], ['whatsapp', $this->telegram->id]);
        $api = $this->as($token);

        foreach ([$this->tgOther, $this->web] as $c) {
            $api->getJson("/api/v1/conversations/{$c->id}")->assertNotFound();
            $api->getJson("/api/v1/conversations/{$c->id}/messages")->assertNotFound();
            $api->getJson("/api/v1/messages?conversation_id={$c->id}")->assertNotFound();
            $api->postJson("/api/v1/conversations/{$c->id}/messages", ['type' => 'text', 'text' => 'hello'])->assertNotFound();
            $api->postJson('/api/v1/conversation-notes', ['conversation_id' => $c->id, 'body' => 'note'])->assertNotFound();
            $api->postJson("/api/v1/conversations/{$c->id}/assign", ['assignee_id' => $user->id])->assertNotFound();
            $api->get("/api/v1/conversations/{$c->id}/transcript")->assertNotFound();
            $api->postJson("/api/v1/conversations/{$c->id}/read")->assertNotFound();
        }
        $hidden = Message::withoutGlobalScopes()->where('conversation_id', $this->tgOther->id)->value('id');
        $api->postJson("/api/v1/messages/{$hidden}/pin")->assertNotFound();
        $api->getJson("/api/v1/messages/{$hidden}/media")->assertNotFound();

        // Notes written by others on a hidden chat don't show up either.
        Tenant::run($this->business->id, fn () => ConversationNote::create(['conversation_id' => $this->web->id, 'user_id' => $this->owner->id, 'body' => 'secret']));
        $this->assertSame([], collect($api->getJson('/api/v1/conversation-notes')->assertOk()->json('data'))->pluck('body')->all());

        // Allowed channels work.
        $api->getJson("/api/v1/conversations/{$this->tg->id}")->assertOk()->assertJsonPath('data.channel', 'telegram');
        $api->postJson("/api/v1/conversations/{$this->tg->id}/messages", ['type' => 'text', 'text' => 'hello'])->assertCreated()->assertJsonPath('data.status', 'sent');
        $api->postJson('/api/v1/conversation-notes', ['conversation_id' => $this->wa->id, 'body' => 'ok'])->assertCreated();
        $api->postJson("/api/v1/conversations/{$this->wa->id}/assign", ['assignee_id' => $user->id])->assertOk();
    }

    public function test_admins_and_unlimited_members_see_everything(): void
    {
        [, $admin] = $this->member(['administrator'], ['whatsapp']); // stored limit is ignored for administrators
        [, $operator] = $this->member(['operator'], null);
        foreach ([$admin, $operator, $this->token] as $token) {
            $this->assertCount(4, $this->as($token)->getJson('/api/v1/conversations')->assertOk()->json('data'));
            $this->as($token)->getJson("/api/v1/conversations/{$this->web->id}")->assertOk();
        }
    }

    public function test_chats_are_not_assigned_to_a_teammate_without_the_channel(): void
    {
        [$limited] = $this->member(['operator'], ['whatsapp']);
        $this->api()->postJson("/api/v1/conversations/{$this->tg->id}/assign", ['assignee_id' => $limited->id])
            ->assertStatus(422)->assertJsonValidationErrors('assignee_id');
        $this->api()->postJson("/api/v1/conversations/{$this->wa->id}/assign", ['assignee_id' => $limited->id])->assertOk();

        // Automatic assignment skips them for a Telegram chat, but picks them for WhatsApp.
        $pick = fn (Conversation $c) => Tenant::run($this->business->id, fn () => app(InboxSettingsService::class)
            ->pickAgent($this->business->id, null, ['auto_assign_mode' => 'least_busy', 'max_open_per_agent' => 0], $c));
        BusinessUser::where('user_id', $this->owner->id)->update(['is_active' => false]);
        $this->assertNull($pick($this->tg));
        $this->assertSame($limited->id, $pick($this->wa));
    }

    public function test_team_settings_set_and_clear_channel_access(): void
    {
        $this->api()->getJson('/api/v1/users/channel-options')->assertOk()
            ->assertJsonPath('data.0.key', 'whatsapp')->assertJsonPath('data.1.key', 'webchat')->assertJsonCount(4, 'data');

        $invite = $this->api()->postJson('/api/v1/users', [
            'name' => 'Lim', 'email' => 'lim@example.com', 'roles' => ['operator'], 'password' => 'Password123',
            'channel_access' => ['webchat', $this->telegram->id],
        ])->assertCreated()->assertJsonPath('data.channel_access', ['webchat', $this->telegram->id]);
        $id = $invite->json('data.id');

        $this->api()->postJson('/api/v1/users', ['name' => 'Bad', 'email' => 'bad@example.com', 'roles' => ['operator'], 'channel_access' => ['not-a-channel']])
            ->assertStatus(422)->assertJsonValidationErrors('channel_access');

        // Narrowing access hands back chats they can no longer open.
        Tenant::run($this->business->id, fn () => $this->tg->update(['assignee_id' => $id]));
        $this->api()->patchJson("/api/v1/users/{$id}", ['channel_access' => ['webchat']])->assertOk()->assertJsonPath('data.channel_access', ['webchat']);
        $this->assertNull($this->tg->fresh()->assignee_id);

        $this->api()->patchJson("/api/v1/users/{$id}", ['channel_access' => []])->assertOk()->assertJsonPath('data.channel_access', null);
        $this->api()->patchJson("/api/v1/users/{$this->owner->id}", ['channel_access' => ['whatsapp']])->assertStatus(422);

        // Only administrators manage it.
        [, $operator] = $this->member(['operator'], null);
        $this->as($operator)->getJson('/api/v1/users/channel-options')->assertForbidden();
        $this->as($operator)->patchJson("/api/v1/users/{$id}", ['channel_access' => ['whatsapp']])->assertForbidden();
    }

    public function test_connection_ids_from_another_workspace_are_rejected_and_never_grant_access(): void
    {
        $owner = $this->owner;
        $mine = $this->business;
        $this->createTenant();
        $foreign = Tenant::run($this->business->id, fn () => ChannelConnection::create(['type' => 'telegram', 'name' => 'Theirs', 'external_id' => '333', 'status' => 'connected']));
        $this->owner = $owner;
        $this->business = $mine;
        $tokenModel = $owner->createToken('again');
        $tokenModel->accessToken->forceFill(['business_id' => $mine->id])->save();
        $this->token = $tokenModel->plainTextToken;

        $this->api()->postJson('/api/v1/users', ['name' => 'X', 'email' => 'x@example.com', 'roles' => ['operator'], 'channel_access' => [$foreign->id]])
            ->assertStatus(422)->assertJsonValidationErrors('channel_access');

        // Even if stored, a foreign id opens nothing here.
        [, $token] = $this->member(['operator'], [$foreign->id]);
        $this->as($token)->getJson('/api/v1/conversations')->assertOk()->assertJsonCount(0, 'data');
        $this->as($token)->getJson("/api/v1/conversations/{$this->tg->id}")->assertNotFound();
    }

    public function test_copilot_only_sees_chats_on_allowed_channels(): void
    {
        [$user] = $this->member(['operator'], [$this->telegram->id]);
        $inbox = Tenant::run($this->business->id, fn () => app(CopilotContext::class)->figures(['operator'], $user))['inbox'];
        $this->assertSame(1, $inbox['unresolved_chats']);
        $this->assertCount(1, $inbox['chats']);

        $all = Tenant::run($this->business->id, fn () => app(CopilotContext::class)->figures(['owner'], $this->owner))['inbox'];
        $this->assertSame(4, $all['unresolved_chats']);
    }

    public function test_inbox_analytics_only_count_the_allowed_channels(): void
    {
        [, $limited] = $this->member(['dashboard_viewer', 'operator'], [$this->telegram->id]);
        $data = $this->as($limited)->getJson('/api/v1/analytics/inbox/overview')->assertOk()->json('data');
        $this->assertSame(1, $data['open_tickets'] ?? $data['current']['open_tickets'] ?? null);

        $all = $this->as($this->token)->getJson('/api/v1/analytics/inbox/overview')->assertOk()->json('data');
        $this->assertSame(4, $all['open_tickets'] ?? $all['current']['open_tickets'] ?? null);
    }

    public function test_new_message_notifications_skip_teammates_without_the_channel(): void
    {
        [$limited] = $this->member(['operator'], ['whatsapp']);
        [$open] = $this->member(['operator'], null);
        $access = app(ChannelAccess::class);
        $ids = [$limited->id, $open->id];
        $this->assertSame([$open->id], $access->filterUsers($this->tg, $ids));
        $this->assertSame($ids, $access->filterUsers($this->wa, $ids));
    }
}
