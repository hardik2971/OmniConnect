<?php

namespace Tests\Feature\Core;

use App\Models\BusinessUser;
use App\Models\Call;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\TeamInboxSetting;
use App\Services\Inbox\ConversationService;
use App\Services\Inbox\OutboundMessageService;
use App\Support\Tenant;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

class WebChatAndDeletedChatsTest extends CoreTestCase
{
    private function inbound(string $text, string $from = '919876543210'): Conversation
    {
        $this->webhook($this->inboundPayload($from, 'wamid.'.uniqid(), ['type' => 'text', 'text' => ['body' => $text]]))->assertOk();

        return Conversation::withTrashed()->where('business_id', $this->business->id)->firstOrFail();
    }

    private function widget(array $body = []): array
    {
        return $this->api()->postJson('/api/v1/chat-widgets', $body + ['name' => 'Main site'])->assertCreated()->json('data');
    }

    /** A request as the customer's website makes it: no sign-in. */
    private function visitor(?string $token = null, string $origin = 'https://shop.example'): static
    {
        Tenant::set(null);
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(array_filter(['Origin' => $origin, 'Accept' => 'application/json', 'X-Visitor-Token' => $token]));
    }

    private function newVisitor(string $key): string
    {
        return $this->visitor()->postJson("/api/v1/widget/$key/session", ['page_url' => 'https://shop.example/p/1?email=a@b.c'])->assertCreated()->json('data.token');
    }

    // ── Deleting chats ───────────────────────────────────────────────────────

    public function test_a_deleted_chat_leaves_the_inbox_and_comes_back_empty_when_the_customer_writes(): void
    {
        $this->createTenant();
        $c = $this->inbound('Old message');
        $this->api()->postJson('/api/v1/conversation-notes', ['conversation_id' => $c->id, 'body' => 'Old note'])->assertCreated();
        $this->api()->postJson("/api/v1/conversations/{$c->id}/tags", ['tags' => ['vip']])->assertOk();
        Tenant::run($this->business->id, fn () => Call::create(['contact_id' => $c->contact_id, 'conversation_id' => $c->id, 'direction' => 'inbound', 'status' => 'completed']));
        $this->travel(5)->seconds();

        $this->api()->deleteJson("/api/v1/conversations/{$c->id}")->assertOk();
        $this->api()->getJson("/api/v1/conversations/{$c->id}")->assertNotFound();
        $this->api()->getJson("/api/v1/conversations/{$c->id}/messages")->assertNotFound();
        $this->assertSame([], $this->api()->getJson('/api/v1/conversations')->json('data'));
        $this->assertSame(0, $this->api()->getJson('/api/v1/conversations/summary')->json('data.all'));
        $this->assertSame(1, Call::withoutGlobalScopes()->count(), 'the call history stays');

        $this->travel(5)->seconds();
        $again = $this->inbound('New message');
        $this->assertSame($c->id, $again->id);
        $row = $this->api()->getJson('/api/v1/conversations')->assertOk()->json('data.0');
        $this->assertSame('New message', $row['last_message']['text']);
        $this->assertSame(1, $row['unread_count']);
        $this->assertSame('open', $row['status']);
        $this->assertSame([], $row['tags']);
        $texts = collect($this->api()->getJson("/api/v1/conversations/{$c->id}/messages")->json('data'))->where('type', 'text')->pluck('text')->all();
        $this->assertSame(['New message'], $texts);
        $this->assertSame([], $this->api()->getJson('/api/v1/conversation-notes?conversation_id='.$c->id)->json('data'));
        $this->assertStringNotContainsString('Old message', $this->api()->get("/api/v1/conversations/{$c->id}/transcript")->getContent());
    }

    public function test_starting_a_chat_again_after_deleting_it_reuses_the_same_one(): void
    {
        $this->createTenant();
        $c = $this->inbound('Hello');
        $this->api()->deleteJson("/api/v1/conversations/{$c->id}")->assertOk();
        $this->api()->postJson('/api/v1/conversations', ['contact_id' => $c->contact_id])->assertCreated()->assertJsonPath('data.id', $c->id)->assertJsonPath('data.last_message', null);
    }

    public function test_only_administrators_delete_chats(): void
    {
        $this->createTenant();
        $c = $this->inbound('Hello');
        BusinessUser::where('user_id', $this->owner->id)->update(['roles' => json_encode(['operator'])]);
        $this->api()->deleteJson("/api/v1/conversations/{$c->id}")->assertForbidden();
    }

    // ── Voice notes ──────────────────────────────────────────────────────────

    public function test_a_recorded_voice_note_is_filed_as_sound(): void
    {
        Storage::fake('public');
        $this->createTenant();
        $mp4 = tempnam(sys_get_temp_dir(), 'voc');
        file_put_contents($mp4, "\x00\x00\x00\x18ftypisom\x00\x00\x02\x00isommp42".str_repeat("\x00", 64));
        $file = new UploadedFile($mp4, 'voice-note.m4a', 'audio/mp4', null, true);
        $this->api()->post('/api/v1/uploads', ['file' => $file])->assertCreated()->assertJsonPath('data.media_type', 'audio')->assertJsonPath('data.mime_type', 'audio/mp4');
    }

    // ── Website chat ─────────────────────────────────────────────────────────

    public function test_a_website_visitor_chats_with_the_team(): void
    {
        $this->createTenant(connected: false); // works without WhatsApp
        $w = $this->widget(['settings' => ['title' => 'Welcome', 'accent_color' => '#112233']]);
        $this->assertMatchesRegularExpression('/^wgt_[a-z0-9]{24}$/', $w['public_key']);
        $this->assertStringContainsString($w['public_key'], $w['embed_code']);
        $key = $w['public_key'];

        $this->visitor()->getJson("/api/v1/widget/$key/config")->assertOk()->assertHeader('Access-Control-Allow-Origin', '*')
            ->assertJsonPath('data.title', 'Welcome')->assertJsonPath('data.shape', 'circle')->assertJsonPath('data.is_open', true)->assertJsonMissingPath('data.allowed_domains');
        $token = $this->newVisitor($key);
        $this->assertSame(0, Contact::withoutGlobalScopes()->count(), 'opening the chat does not make a contact');
        $this->visitor($token)->postJson("/api/v1/widget/$key/profile", ['name' => 'Ravi', 'email' => 'ravi@example.com', 'phone' => '+91 98765 43210'])->assertOk();

        $body = ['text' => 'Do you ship to Pune?', 'client_message_id' => 'm1'];
        $sent = $this->visitor($token)->postJson("/api/v1/widget/$key/messages", $body)->assertCreated()->json('data');
        $this->assertSame('visitor', $sent['from']);
        $this->assertSame($sent['id'], $this->visitor($token)->postJson("/api/v1/widget/$key/messages", $body)->json('data.id'), 'a repeated send is not saved twice');

        $contact = Contact::withoutGlobalScopes()->sole();
        $this->assertNull($contact->wa_id, 'an unchecked number is not used as the WhatsApp number');
        $this->assertSame('+91 98765 43210', $contact->getAttribute('attributes')['website_phone']);
        $this->assertFalse($contact->allow_campaign);
        $row = $this->api()->getJson('/api/v1/conversations?channel=webchat')->assertOk()->assertJsonCount(1, 'data')->json('data.0');
        $this->assertSame(['webchat', 'Ravi', null, 'open'], [$row['channel'], $row['contact']['name'], $row['contact']['phone'], $row['window_state']]);
        $this->assertSame(1, $this->api()->getJson('/api/v1/conversations/summary')->json('data.channels.webchat.total'));

        $id = $row['id'];
        $reply = $this->api()->postJson("/api/v1/conversations/$id/messages", ['type' => 'text', 'text' => 'Yes, we do.'])->assertCreated()->json('data');
        $this->assertSame('sent', $reply['status']);
        $this->assertSame([], $this->graphCalls, 'nothing goes to WhatsApp');

        $thread = $this->visitor($token)->getJson("/api/v1/widget/$key/messages?seen=1")->assertOk()->json('data.messages');
        $this->assertSame(['Do you ship to Pune?', 'Yes, we do.'], array_column($thread, 'text'));
        $this->assertNull($thread[1]['name'], 'the agent did not choose to show their name');
        $this->assertSame('read', Message::withoutGlobalScopes()->find($reply['id'])->status);
        $this->assertSame([], $this->visitor($token)->getJson("/api/v1/widget/$key/messages?after={$reply['id']}")->json('data.messages'));

        Tenant::run($this->business->id, fn () => TeamInboxSetting::updateOrCreate(['user_id' => $this->owner->id], ['show_agent_name' => true]));
        $this->assertSame('Owner', $this->visitor($token)->getJson("/api/v1/widget/$key/messages")->json('data.messages.1.name'));

        // Long after WhatsApp's 24 hours the team can still answer here.
        $this->travel(3)->days();
        $this->api()->postJson("/api/v1/conversations/$id/messages", ['type' => 'text', 'text' => 'Still there?'])->assertCreated()->assertJsonPath('data.status', 'sent');
    }

    public function test_visitors_see_only_their_own_chat(): void
    {
        $this->createTenant();
        $key = $this->widget()['public_key'];
        [$a, $b] = [$this->newVisitor($key), $this->newVisitor($key)];
        $this->visitor($a)->postJson("/api/v1/widget/$key/messages", ['text' => 'Private'])->assertCreated();
        $this->visitor($b)->getJson("/api/v1/widget/$key/messages")->assertOk()->assertJsonPath('data.messages', []);
        $this->visitor('wrong')->getJson("/api/v1/widget/$key/messages")->assertUnauthorized();
        $this->visitor()->getJson("/api/v1/widget/$key/messages")->assertUnauthorized();

        $other = $this->widget(['name' => 'Second site'])['public_key'];
        $this->visitor($a)->getJson("/api/v1/widget/$other/messages")->assertUnauthorized();
    }

    public function test_a_widget_works_only_on_its_websites_and_while_it_is_on(): void
    {
        $this->createTenant();
        $w = $this->widget(['allowed_domains' => ['https://www.Shop.example/home', 'shop.example']]);
        $this->assertSame(['shop.example'], $w['allowed_domains']);
        $url = "/api/v1/widget/{$w['public_key']}/config";
        $this->visitor()->getJson($url)->assertOk();
        $this->visitor(null, 'https://blog.shop.example')->getJson($url)->assertOk();
        $this->visitor(null, 'https://notshop.example')->getJson($url)->assertForbidden();
        $this->visitor(null, 'https://shop.example.evil.test')->getJson($url)->assertForbidden();
        $this->visitor()->call('OPTIONS', $url, server: ['HTTP_ORIGIN' => 'https://shop.example', 'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST'])
            ->assertNoContent()->assertHeader('Access-Control-Allow-Origin', '*');

        $this->api()->patchJson("/api/v1/chat-widgets/{$w['id']}", ['is_active' => false, 'settings' => ['position' => 'left']])->assertOk()->assertJsonPath('data.settings.position', 'left');
        $this->visitor()->getJson($url)->assertNotFound();
        $this->api()->postJson('/api/v1/chat-widgets', ['name' => 'x', 'allowed_domains' => ['not a site']])->assertUnprocessable();
        $this->api()->postJson('/api/v1/chat-widgets', ['name' => 'x', 'settings' => ['avatar_url' => 'javascript:alert(1)']])->assertUnprocessable();
    }

    public function test_the_rest_of_the_api_stays_closed_to_other_websites(): void
    {
        $this->createTenant();
        $this->visitor()->getJson('/api/v1/conversations')->assertUnauthorized()->assertHeaderMissing('Access-Control-Allow-Origin');
    }

    public function test_files_options_and_blocked_visitors(): void
    {
        Storage::fake('public');
        $this->createTenant();
        $w = $this->widget();
        $key = $w['public_key'];
        $token = $this->newVisitor($key);
        $this->visitor($token)->post("/api/v1/widget/$key/uploads", ['file' => UploadedFile::fake()->image('shoe.png')])->assertCreated()->assertJsonPath('data.type', 'image');
        $this->visitor($token)->post("/api/v1/widget/$key/uploads", ['file' => UploadedFile::fake()->create('x.html', 1, 'text/html')])->assertUnprocessable();
        $c = Conversation::withoutGlobalScopes()->with('contact')->sole();

        $sendAs = fn (callable $fn) => Tenant::run($this->business->id, fn () => $fn(app(OutboundMessageService::class), $c->fresh()));
        $sendAs(fn ($out, $chat) => $out->sendInteractive($chat, ['type' => 'button', 'body' => ['text' => 'Pick one'], 'action' => ['buttons' => [['type' => 'reply', 'reply' => ['id' => 'opt_1', 'title' => 'Sizes']]]]], null));
        $form = $sendAs(fn ($out, $chat) => $out->sendInteractive($chat, ['type' => 'flow', 'body' => ['text' => 'Form'], 'action' => []], null));
        $this->assertSame(['failed', 'WHATSAPP_ONLY'], [$form->status, $form->error_code]);
        $last = collect($this->visitor($token)->getJson("/api/v1/widget/$key/messages")->json('data.messages'))->last();
        $this->assertSame([['id' => 'opt_1', 'title' => 'Sizes']], $last['options'], 'the failed form is not shown to the visitor');
        $this->visitor($token)->postJson("/api/v1/widget/$key/messages", ['option' => $last['options'][0]])->assertCreated()->assertJsonPath('data.text', 'Sizes');
        $this->assertSame('opt_1', Message::withoutGlobalScopes()->where('type', 'interactive')->where('direction', 'inbound')->sole()->payload['button_reply']['id']);
        $this->api()->postJson("/api/v1/conversations/{$c->id}/messages", ['type' => 'template', 'template' => ['name' => 'x']])->assertUnprocessable();

        $this->api()->patchJson("/api/v1/chat-widgets/{$w['id']}", ['settings' => ['allow_files' => false]])->assertOk();
        $this->visitor($token)->post("/api/v1/widget/$key/uploads", ['file' => UploadedFile::fake()->image('a.png')])->assertForbidden();
        $this->api()->postJson("/api/v1/conversations/{$c->id}/block")->assertOk();
        $this->visitor($token)->postJson("/api/v1/widget/$key/messages", ['text' => 'hi'])->assertForbidden();
        $this->assertSame([], $this->graphCalls);
    }

    public function test_visitors_are_left_out_of_whatsapp_sending(): void
    {
        $this->createTenant();
        $key = $this->widget()['public_key'];
        $this->visitor($this->newVisitor($key))->postJson("/api/v1/widget/$key/messages", ['text' => 'hi'])->assertCreated();
        $contact = Contact::withoutGlobalScopes()->sole();
        $this->assertStringStartsWith('Website visitor', $contact->name);
        Tenant::run($this->business->id, fn () => $this->assertTrue(app(ConversationService::class)->findOrCreateForContact($contact)->isWebchat()));
        $list = $this->api()->getJson('/api/v1/contacts')->assertOk()->json('data.0');
        $this->assertNull($list['phone']);

        $manual = Tenant::run($this->business->id, fn () => Contact::create(['name' => 'No number']));
        $this->api()->postJson('/api/v1/conversations', ['contact_id' => $manual->id])->assertUnprocessable();
        $this->api()->patchJson("/api/v1/contacts/{$contact->id}", ['country_code' => '91', 'contact_no' => '9876543210'])->assertOk()->assertJsonPath('data.phone', '+919876543210');
    }

    public function test_one_visitor_cannot_flood_the_inbox(): void
    {
        $this->createTenant();
        $key = $this->widget()['public_key'];
        $token = $this->newVisitor($key);
        foreach (range(1, 20) as $i) {
            $this->visitor($token)->postJson("/api/v1/widget/$key/messages", ['text' => "n$i"])->assertCreated();
        }
        $this->visitor($token)->postJson("/api/v1/widget/$key/messages", ['text' => 'one more'])->assertTooManyRequests();
    }
}
