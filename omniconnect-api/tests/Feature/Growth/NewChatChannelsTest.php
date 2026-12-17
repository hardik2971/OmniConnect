<?php

namespace Tests\Feature\Growth;

use App\Models\BusinessUser;
use App\Models\ChannelConnection;
use App\Models\ChannelIdentity;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\User;
use App\Support\Tenant;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Core\CoreTestCase;

/** Starting a chat on SMS, Telegram, Messenger or Instagram from the inbox. */
class NewChatChannelsTest extends CoreTestCase
{
    private ChannelConnection $sms;

    private ChannelConnection $telegram;

    private ChannelConnection $messenger;

    /** @var array<int, string> */
    private array $urls = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->createTenant();
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(function ($r) {
            $this->urls[] = $r->url();

            return Http::response(match (true) {
                str_contains($r->url(), 'api.twilio.com') => ['sid' => 'SM'.count($this->urls)],
                str_contains($r->url(), 'api.telegram.org') => ['ok' => true, 'result' => ['message_id' => 5]],
                default => ['recipient_id' => '1', 'message_id' => 'm_1'],
            });
        });
        Tenant::run($this->business->id, function () {
            $this->sms = ChannelConnection::create(['type' => 'sms', 'name' => '+15550001111', 'external_id' => '+15550001111', 'status' => 'connected',
                'credentials' => ['account_sid' => 'AC'.str_repeat('a', 32), 'auth_token' => 'secret', 'number_sid' => 'PN1']]);
            $this->telegram = ChannelConnection::create(['type' => 'telegram', 'name' => 'Shop bot', 'external_id' => '111', 'status' => 'connected',
                'credentials' => ['bot_token' => '123456789:AAEabcdefghijklmnopqrstuvwxyz012345']]);
            $this->messenger = ChannelConnection::create(['type' => 'messenger', 'name' => 'Shop page', 'external_id' => '999', 'status' => 'connected',
                'credentials' => ['page_token' => 'tok']]);
        });
    }

    private function as(string $token): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json']);
    }

    private function member(?array $access): string
    {
        $user = User::create(['name' => 'Agent', 'email' => uniqid('a').'@example.com', 'password' => 'Password123', 'is_email_verified' => true]);
        BusinessUser::create(['business_id' => $this->business->id, 'user_id' => $user->id, 'roles' => ['operator'], 'channel_access' => $access, 'accepted_at' => now(), 'is_active' => true]);
        $t = $user->createToken('test');
        $t->accessToken->forceFill(['business_id' => $this->business->id])->save();

        return $t->plainTextToken;
    }

    private function contactOn(ChannelConnection $c, string $name, ?string $waId = null): Contact
    {
        return Tenant::run($this->business->id, function () use ($c, $name, $waId) {
            $contact = Contact::create(['name' => $name, 'wa_id' => $waId]);
            ChannelIdentity::create(['channel_connection_id' => $c->id, 'contact_id' => $contact->id, 'external_id' => 'ext-'.$name, 'last_seen_at' => now()->subDay()]);

            return $contact;
        });
    }

    public function test_lists_the_channels_a_member_can_start_on(): void
    {
        Tenant::run($this->business->id, fn () => $this->messenger->update(['is_enabled' => false]));
        $rows = collect($this->api()->getJson('/api/v1/conversations/channels')->assertOk()->json('data'))->keyBy('key');
        $this->assertEqualsCanonicalizing(['whatsapp', $this->sms->id, $this->telegram->id, $this->messenger->id], $rows->keys()->all());
        $this->assertTrue($rows['whatsapp']['can_start']);
        $this->assertSame('any_number', $rows[$this->sms->id]['reach']);
        $this->assertSame('existing_contacts', $rows[$this->telegram->id]['reach']);
        $this->assertFalse($rows[$this->messenger->id]['can_start']);

        $limited = collect($this->as($this->member([$this->telegram->id]))->getJson('/api/v1/conversations/channels')->assertOk()->json('data'))->pluck('key')->all();
        $this->assertSame([$this->telegram->id], $limited);
    }

    public function test_sms_can_start_a_chat_with_any_number(): void
    {
        $res = $this->api()->postJson('/api/v1/conversations', [
            'connection_id' => $this->sms->id, 'contact_no' => '+14155550123', 'name' => 'Sam', 'text' => 'Hello from the shop',
        ])->assertCreated()->assertJsonPath('data.channel', 'sms')->assertJsonPath('data.message.status', 'sent');

        $conversation = Conversation::withoutGlobalScopes()->findOrFail($res->json('data.id'));
        $this->assertSame('sms', $conversation->channel);
        $this->assertSame($this->owner->id, $conversation->assignee_id);
        $this->assertTrue(ChannelIdentity::withoutGlobalScopes()->where('channel_connection_id', $this->sms->id)->where('external_id', '+14155550123')->exists());
        $this->assertCount(1, array_filter($this->urls, fn ($u) => str_contains($u, 'api.twilio.com')));

        // Starting again reuses the same chat and contact.
        $again = $this->api()->postJson('/api/v1/conversations', ['connection_id' => $this->sms->id, 'contact_no' => '+14155550123'])->assertCreated();
        $this->assertSame($conversation->id, $again->json('data.id'));
        $this->assertSame(1, Contact::withoutGlobalScopes()->where('wa_id', '14155550123')->count());
    }

    public function test_telegram_only_reaches_people_who_wrote_to_the_bot(): void
    {
        $stranger = Tenant::run($this->business->id, fn () => Contact::create(['name' => 'Stranger', 'wa_id' => '919811111111']));
        $this->api()->postJson('/api/v1/conversations', ['connection_id' => $this->telegram->id, 'contact_id' => $stranger->id, 'text' => 'Hi'])
            ->assertStatus(422)->assertJsonValidationErrors('contact_id');
        $this->api()->postJson('/api/v1/conversations', ['connection_id' => $this->telegram->id, 'contact_no' => '+919811111111'])
            ->assertStatus(422)->assertJsonValidationErrors('contact_id');

        $known = $this->contactOn($this->telegram, 'Tara');
        $this->assertSame([$known->id], collect($this->api()->getJson('/api/v1/conversations/channel-contacts?connection_id='.$this->telegram->id)->assertOk()->json('data'))->pluck('id')->all());

        $this->api()->postJson('/api/v1/conversations', ['connection_id' => $this->telegram->id, 'contact_id' => $known->id, 'text' => 'Your order shipped'])
            ->assertCreated()->assertJsonPath('data.channel', 'telegram')->assertJsonPath('data.message.status', 'sent');
        $this->assertNotEmpty(array_filter($this->urls, fn ($u) => str_contains($u, '/sendMessage')));
    }

    public function test_messenger_explains_a_closed_window_instead_of_sending(): void
    {
        $contact = $this->contactOn($this->messenger, 'Mia');
        Tenant::run($this->business->id, fn () => Conversation::create(['contact_id' => $contact->id, 'channel' => 'messenger', 'status' => 'solved',
            'last_inbound_at' => now()->subDays(3), 'window_expires_at' => now()->subDays(2), 'last_message_at' => now()->subDays(3)]));

        $this->api()->postJson('/api/v1/conversations', ['connection_id' => $this->messenger->id, 'contact_id' => $contact->id, 'text' => 'Hi'])
            ->assertStatus(409)->assertJsonPath('message', fn ($m) => str_contains($m, '24 hours'));
        $this->assertSame([], $this->urls);

        // Opening the chat without a message is still fine.
        $this->api()->postJson('/api/v1/conversations', ['connection_id' => $this->messenger->id, 'contact_id' => $contact->id])
            ->assertCreated()->assertJsonPath('data.window_state', 'expired');
    }

    public function test_switched_off_disconnected_and_forbidden_channels_are_refused(): void
    {
        $contact = $this->contactOn($this->telegram, 'Tom');
        Tenant::run($this->business->id, fn () => $this->telegram->update(['is_enabled' => false]));
        $this->api()->postJson('/api/v1/conversations', ['connection_id' => $this->telegram->id, 'contact_id' => $contact->id, 'text' => 'Hi'])->assertStatus(409);

        Tenant::run($this->business->id, fn () => $this->sms->update(['status' => 'disconnected']));
        $this->api()->postJson('/api/v1/conversations', ['connection_id' => $this->sms->id, 'contact_no' => '+14155550123'])->assertStatus(409);

        $limited = $this->member([$this->sms->id]);
        $this->as($limited)->postJson('/api/v1/conversations', ['connection_id' => $this->messenger->id, 'contact_id' => $contact->id])->assertForbidden();
        $this->as($limited)->postJson('/api/v1/conversations', ['contact_no' => '+919811111111'])->assertForbidden(); // no WhatsApp for them
        $this->as($limited)->getJson('/api/v1/conversations/channel-contacts?connection_id='.$this->telegram->id)->assertForbidden();
        $this->assertSame([], $this->urls);
    }

    public function test_another_workspaces_connection_is_not_found(): void
    {
        $owner = $this->owner;
        $token = $this->token;
        $mine = $this->business;
        $this->createTenant();
        $foreign = Tenant::run($this->business->id, fn () => ChannelConnection::create(['type' => 'sms', 'name' => 'x', 'external_id' => '+15550002222', 'status' => 'connected']));
        $this->owner = $owner;
        $this->business = $mine;

        $this->as($token)->postJson('/api/v1/conversations', ['connection_id' => $foreign->id, 'contact_no' => '+14155550123'])->assertNotFound();
        $this->as($token)->getJson('/api/v1/conversations/channel-contacts?connection_id='.$foreign->id)->assertNotFound();
    }
}
