<?php

namespace Tests\Feature\Core;

use App\Models\ChannelConnection;
use App\Models\ConnectedAccount;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\MediaUpload;
use App\Models\Message;
use App\Services\Channels\ChannelDriver;
use App\Services\Channels\SmsDriver;
use App\Services\Inbox\OutboundMessageService;
use App\Support\Tenant;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

class ChannelsTest extends CoreTestCase
{
    private const BOT = '123456789:AAEabcdefghijklmnopqrstuvwxyz012345';

    private const SID = 'ACaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    /** @var array<int, array{url: string, data: array}> */
    private array $calls = [];

    private int $n = 100;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'https://api.test', 'services.meta.app_id' => 'app', 'services.frontend_url' => 'https://front.test']);
        Storage::fake('public');
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(function ($r) {
            $url = strtok($r->url(), '?');
            $this->calls[] = ['url' => $url, 'data' => $r->data(), 'method' => $r->method()];

            return Http::response(match (true) {
                str_ends_with($url, '/getMe') => ['ok' => true, 'result' => ['id' => 123456789, 'first_name' => 'Shop bot', 'username' => 'shop_bot']],
                str_ends_with($url, '/getFile') => ['ok' => true, 'result' => ['file_path' => 'photos/a.png', 'file_size' => 70]],
                str_contains($url, '/file/bot') => base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='),
                str_contains($url, 'api.telegram.org') => ['ok' => true, 'result' => ['message_id' => ++$this->n]],
                str_ends_with($url, '/IncomingPhoneNumbers.json') => ['incoming_phone_numbers' => [['sid' => 'PN1', 'friendly_name' => 'Main', 'capabilities' => ['sms' => true, 'voice' => true]]]],
                str_ends_with($url, '/Messages.json') => ['sid' => 'SM'.(++$this->n)],
                str_contains($url, 'api.twilio.com') => ['sid' => 'PN1'],
                str_ends_with($url, '/me/accounts') => ['data' => [['id' => '777', 'name' => 'My Shop', 'access_token' => 'PAGE', 'instagram_business_account' => ['id' => '888', 'username' => 'myshop']]]],
                str_ends_with($url, '/me') => ['id' => '777', 'name' => 'My Shop', 'instagram_business_account' => ['id' => '888', 'username' => 'myshop', 'name' => 'My Shop IG']],
                str_ends_with($url, '/oauth/access_token') => ['access_token' => 'USER', 'expires_in' => 5000000],
                str_ends_with($url, '/777/messages') => ['message_id' => 'm_'.(++$this->n)],
                str_ends_with($url, '/555') => ['first_name' => 'Asha', 'last_name' => 'Rao', 'name' => 'Asha Rao'],
                default => ['success' => true],
            });
        });
    }

    private function outside(): static
    {
        Tenant::set(null);
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();

        return $this;
    }

    private function telegram(): ChannelConnection
    {
        $id = $this->api()->postJson('/api/v1/channels', ['type' => 'telegram', 'bot_token' => self::BOT])->assertCreated()->json('data.id');

        return ChannelConnection::withoutGlobalScopes()->findOrFail($id);
    }

    private function fromTelegram(ChannelConnection $c, array $update): TestResponse
    {
        return $this->outside()->postJson('/api/v1/webhooks/channels/'.$c->id, $update, ['X-Telegram-Bot-Api-Secret-Token' => $c->secret('secret')]);
    }

    private function telegramText(int $id, string $text, array $more = []): array
    {
        return ['message' => ['message_id' => $id, 'date' => now()->timestamp, 'text' => $text, 'chat' => ['id' => 42, 'type' => 'private'],
            'from' => ['id' => 42, 'first_name' => 'Asha', 'last_name' => 'Rao', 'username' => 'asha']] + $more];
    }

    private function chat(string $channel): Conversation
    {
        return Conversation::withoutGlobalScopes()->where('channel', $channel)->with('contact')->sole();
    }

    private function choices(Conversation $c): Message
    {
        return Tenant::run($c->business_id, fn () => app(OutboundMessageService::class)->sendInteractive($c, ['type' => 'button', 'body' => ['text' => 'Which size?'], 'action' => ['buttons' => [
            ['type' => 'reply', 'reply' => ['id' => 'size_small_'.str_repeat('x', 80), 'title' => 'Small']], ['type' => 'reply', 'reply' => ['id' => 'size_large', 'title' => 'Large']],
        ]]], null));
    }

    public function test_telegram_messages_reach_the_inbox_and_answers_go_back(): void
    {
        $this->createTenant(connected: false);
        $c = $this->telegram();
        $hook = collect($this->calls)->first(fn ($x) => str_ends_with($x['url'], '/setWebhook'));
        $this->assertSame('https://api.test/api/v1/webhooks/channels/'.$c->id, $hook['data']['url']);
        $this->assertStringNotContainsString(self::BOT, (string) $c->getRawOriginal('credentials'));
        $this->assertStringNotContainsString(self::BOT, $this->api()->getJson('/api/v1/channels')->assertOk()->getContent());

        $this->outside()->postJson('/api/v1/webhooks/channels/'.$c->id, $this->telegramText(1, 'Hi'), ['X-Telegram-Bot-Api-Secret-Token' => 'wrong'])->assertStatus(401);
        $this->fromTelegram($c, $this->telegramText(1, 'Hi'))->assertOk();
        $this->fromTelegram($c, $this->telegramText(1, 'Hi'))->assertOk(); // repeated delivery
        $chat = $this->chat('telegram');
        $this->assertSame('Asha Rao', $chat->contact->name);
        $this->assertNull($chat->contact->wa_id);
        $this->assertFalse($chat->contact->allow_campaign);
        $this->assertSame(1, $chat->unread_count);

        $m = $this->api()->postJson("/api/v1/conversations/{$chat->id}/messages", ['type' => 'text', 'text' => 'Hello Asha'])->assertCreated()->json('data');
        $this->assertSame('sent', $m['status']);
        $sent = end($this->calls);
        $this->assertSame(['chat_id' => '42', 'text' => 'Hello Asha'], $sent['data']);

        $this->travel(2)->days(); // no 24-hour limit here
        $this->api()->postJson("/api/v1/conversations/{$chat->id}/messages", ['type' => 'text', 'text' => 'Still there?'])->assertCreated();
        $this->api()->getJson('/api/v1/conversations?channel=telegram')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.window_state', 'open');
        $this->api()->getJson('/api/v1/conversations/summary')->assertJsonPath('data.channels.telegram.total', 1)->assertJsonPath('data.channels.all.total', 1);
        $this->api()->postJson("/api/v1/conversations/{$chat->id}/messages", ['type' => 'template', 'template' => ['name' => 'x', 'language' => 'en']])->assertStatus(422);

        $this->fromTelegram($c, ['message' => ['message_id' => 9, 'text' => 'group talk', 'chat' => ['id' => -5, 'type' => 'group'], 'from' => ['id' => 43, 'first_name' => 'X']]])->assertOk();
        $this->assertSame(1, Contact::withoutGlobalScopes()->count(), 'people in a group are not customers');
    }

    public function test_telegram_buttons_pictures_and_disconnect(): void
    {
        $this->createTenant(connected: false);
        $c = $this->telegram();
        $this->fromTelegram($c, $this->telegramText(1, 'Hi'));
        $chat = $this->chat('telegram');
        $asked = $this->choices($chat);
        $this->assertSame('sent', $asked->status, (string) $asked->error_message);
        $keys = end($this->calls)['data']['reply_markup']['inline_keyboard'];
        $this->assertLessThanOrEqual(64, strlen($keys[0][0]['callback_data']), 'Telegram refuses longer ones');

        $this->fromTelegram($c, ['callback_query' => ['id' => 'q1', 'data' => $keys[1][0]['callback_data'], 'from' => ['id' => 42, 'first_name' => 'Asha']]])->assertOk();
        $tap = Message::withoutGlobalScopes()->where('direction', 'inbound')->latest('created_at')->orderByDesc('id')->where('type', 'interactive')->sole();
        $this->assertSame('Large', $tap->text);
        $this->assertSame('size_large', $tap->payload['button_reply']['id']);

        $this->fromTelegram($c, ['message' => ['message_id' => 5, 'caption' => 'Look', 'photo' => [['file_id' => 's'], ['file_id' => 'big']], 'chat' => ['id' => 42, 'type' => 'private'], 'from' => ['id' => 42]]])->assertOk();
        $photo = Message::withoutGlobalScopes()->where('type', 'image')->sole();
        $this->assertSame('Look', $photo->text);
        Storage::disk('public')->assertExists(MediaUpload::withoutGlobalScopes()->findOrFail($photo->media_id)->path);

        $this->api()->deleteJson('/api/v1/channels/'.$c->id)->assertOk();
        $this->assertNull($c->fresh()->credentials);
        $this->fromTelegram($c->fresh(), $this->telegramText(6, 'Anyone?'))->assertNotFound();
        $m = $this->api()->postJson("/api/v1/conversations/{$chat->id}/messages", ['type' => 'text', 'text' => 'Hello'])->json('data');
        $this->assertSame('failed', $m['status']);
        $this->assertStringContainsString('not connected any more', json_encode($m));

        // The same bot again: the same person, not a second contact.
        $again = $this->telegram();
        $this->assertSame($c->id, $again->id);
        $this->fromTelegram($again, $this->telegramText(7, 'Back'))->assertOk();
        $this->assertSame(1, Contact::withoutGlobalScopes()->count());
    }

    private function fromTwilio(ChannelConnection $c, array $fields, ?string $signature = null): TestResponse
    {
        $signature ??= SmsDriver::signature('secret-token', ChannelDriver::webhookUrl($c), $fields);

        return $this->outside()->call('POST', '/api/v1/webhooks/channels/'.$c->id, [], [], [], ['HTTP_X_TWILIO_SIGNATURE' => $signature, 'CONTENT_TYPE' => 'application/x-www-form-urlencoded'], http_build_query($fields));
    }

    public function test_sms_joins_the_known_contact_and_numbers_pick_a_choice(): void
    {
        $this->createTenant();
        $known = Tenant::run($this->business->id, fn () => Contact::create(['name' => 'Known', 'country_code' => '91', 'phone' => '9876543210', 'wa_id' => '919876543210']));
        $id = $this->api()->postJson('/api/v1/channels', ['type' => 'sms', 'account_sid' => self::SID, 'auth_token' => 'secret-token', 'phone_number' => '+1 500 555 0006'])->assertCreated()->json('data.id');
        $c = ChannelConnection::withoutGlobalScopes()->findOrFail($id);
        $in = ['MessageSid' => 'SMin1', 'SmsStatus' => 'received', 'From' => '+919876543210', 'To' => '+15005550006', 'Body' => ' Hello ', 'NumMedia' => '0', 'FromCity' => ''];
        $this->fromTwilio($c, $in, 'bad')->assertStatus(401);
        $this->fromTwilio($c, $in)->assertOk()->assertHeader('Content-Type', 'text/xml; charset=UTF-8');
        $chat = $this->chat('sms');
        $this->assertSame($known->id, $chat->contact_id);

        $asked = $this->choices($chat);
        $body = end($this->calls)['data'];
        $this->assertSame("Which size?\n\n1. Small\n2. Large", $body['Body']);
        $this->assertSame('+919876543210', $body['To']);
        $this->fromTwilio($c, ['MessageSid' => 'SMin2', 'SmsStatus' => 'received', 'From' => '+919876543210', 'Body' => '2.'])->assertOk();
        $this->assertSame('size_large', Message::withoutGlobalScopes()->where('direction', 'inbound')->where('type', 'interactive')->sole()->payload['button_reply']['id']);

        $sid = last(explode(':', $asked->wamid));
        $this->fromTwilio($c, ['MessageSid' => $sid, 'SmsStatus' => 'undelivered', 'MessageStatus' => 'undelivered', 'ErrorCode' => '30003', 'From' => '+15005550006', 'To' => '+919876543210'])->assertOk();
        $this->assertSame('failed', $asked->fresh()->status);
        $this->assertStringContainsString('30003', $asked->fresh()->error_message);
        $this->assertSame(1, Contact::withoutGlobalScopes()->count(), 'a delivery report is not a message');
    }

    private function connectMeta(): void
    {
        $url = $this->api()->postJson('/api/v1/connected-accounts/meta/start')->assertOk()->json('data.url');
        parse_str(parse_url($url, PHP_URL_QUERY), $q);
        $this->assertSame('https://front.test/connect/meta', $q['redirect_uri']);
        $this->api()->postJson('/api/v1/connected-accounts/meta/finish', ['code' => 'abc', 'state' => $q['state']])->assertOk()->assertJsonPath('data.connected', true);
    }

    private function fromMeta(array $payload, ?string $signature = null): TestResponse
    {
        $raw = json_encode($payload);

        return $this->outside()->call('POST', '/api/v1/webhooks/meta', [], [], [], ['HTTP_X_HUB_SIGNATURE_256' => $signature ?? 'sha256='.hash_hmac('sha256', $raw, 'test-app-secret'), 'CONTENT_TYPE' => 'application/json'], $raw);
    }

    public function test_messenger_and_instagram_share_a_page_and_keep_the_24_hour_rule(): void
    {
        $this->createTenant(connected: false);
        $this->connectMeta();
        $pages = $this->api()->getJson('/api/v1/connected-accounts/meta/pages')->assertOk();
        $pages->assertJsonPath('data.0.instagram.username', 'myshop');
        $this->assertStringNotContainsString('PAGE', $pages->getContent());
        $this->api()->postJson('/api/v1/channels', ['type' => 'messenger', 'page_id' => '999'])->assertStatus(422);
        $page = $this->api()->postJson('/api/v1/channels', ['type' => 'messenger', 'page_id' => '777'])->assertCreated()->json('data.id');
        $this->api()->postJson('/api/v1/channels', ['type' => 'instagram', 'page_id' => '777'])->assertCreated()->assertJsonPath('data.external_id', '888');

        $say = fn (string $object, string $entry, array $event) => ['object' => $object, 'entry' => [['id' => $entry, 'messaging' => [['sender' => ['id' => '555'], 'recipient' => ['id' => $entry], 'timestamp' => now()->getTimestampMs()] + $event]]]];
        $this->fromMeta($say('page', '777', ['message' => ['mid' => 'm_in1', 'text' => 'Hi']]), 'sha256=bad')->assertStatus(401);
        $this->fromMeta($say('page', '777', ['message' => ['mid' => 'm_in1', 'text' => 'Hi']]))->assertOk();
        $this->fromMeta($say('instagram', '888', ['message' => ['mid' => 'ig_1', 'text' => 'Hi from Instagram']]))->assertOk();
        $this->fromMeta($say('page', '777', ['message' => ['mid' => 'm_echo', 'is_echo' => true, 'text' => 'own']]))->assertOk();
        $chat = $this->chat('messenger');
        $this->assertSame('Asha Rao', $chat->contact->name);
        $this->assertSame('Hi from Instagram', $this->chat('instagram')->last_message_preview);

        $asked = $this->choices($chat);
        $reply = end($this->calls)['data']['message']['quick_replies'][0];
        $this->fromMeta($say('page', '777', ['message' => ['mid' => 'm_in2', 'text' => 'Small', 'quick_reply' => ['payload' => $reply['payload']]]]))->assertOk();
        $this->assertStringStartsWith('size_small_', Message::withoutGlobalScopes()->where('type', 'interactive')->where('direction', 'inbound')->sole()->payload['button_reply']['id']);
        $this->fromMeta($say('page', '777', ['read' => ['watermark' => now()->addSecond()->getTimestampMs()]]))->assertOk();
        $this->assertSame('read', $asked->fresh()->status);

        // The Page stays linked to the app while Instagram still uses it.
        $this->api()->deleteJson('/api/v1/channels/'.$page)->assertOk();
        $this->assertFalse(collect($this->calls)->contains(fn ($x) => $x['method'] === 'DELETE'));

        $this->travel(25)->hours();
        $ig = $this->chat('instagram');
        $this->api()->postJson("/api/v1/conversations/{$ig->id}/messages", ['type' => 'text', 'text' => 'Late'])->assertStatus(400);
        $this->api()->getJson("/api/v1/conversations/{$ig->id}")->assertJsonPath('data.window_state', 'expired');
    }

    public function test_a_sign_in_can_only_be_finished_by_the_person_who_started_it(): void
    {
        $this->createTenant(connected: false);
        parse_str(parse_url($this->api()->postJson('/api/v1/connected-accounts/meta/start')->json('data.url'), PHP_URL_QUERY), $q);
        $this->outside()->createTenant(connected: false);
        $this->api()->postJson('/api/v1/connected-accounts/meta/finish', ['code' => 'abc', 'state' => $q['state']])->assertStatus(422);
        $this->assertSame(0, ConnectedAccount::withoutGlobalScopes()->count());
        config(['services.salesforce.client_id' => null, 'services.salesforce.client_secret' => null]);
        $this->api()->postJson('/api/v1/connected-accounts/salesforce/start')->assertStatus(501);
    }

    public function test_an_account_belongs_to_one_workspace_and_only_administrators_connect(): void
    {
        $this->createTenant(connected: false);
        $this->telegram();
        $this->outside()->createTenant(connected: false);
        $this->api()->postJson('/api/v1/channels', ['type' => 'telegram', 'bot_token' => self::BOT])->assertStatus(409);
        $this->outside()->createTenant(['operator']);
        $this->api()->getJson('/api/v1/channels')->assertForbidden();
        $this->api()->getJson('/api/v1/connected-accounts')->assertForbidden();
    }
}
