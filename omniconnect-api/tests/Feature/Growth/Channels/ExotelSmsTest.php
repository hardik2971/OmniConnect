<?php

namespace Tests\Feature\Growth\Channels;

use App\Models\Business;
use App\Models\BusinessUser;
use App\Models\Campaign;
use App\Models\ChannelConnection;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use App\Services\Campaigns\CampaignDispatcher;
use App\Services\Channels\Sms\ExotelSms;
use App\Services\Channels\SmsDriver;
use App\Support\Tenant;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Core\CoreTestCase;

/** Exotel as the provider of an SMS number: connect, send with DLT fields, delivery reports and incoming SMS. */
class ExotelSmsTest extends CoreTestCase
{
    private const HOST = 'https://api.in.exotel.com/v1/Accounts/shop1';

    private const INPUT = [
        'type' => 'sms', 'provider' => 'exotel', 'api_key' => 'key-1234567890', 'api_token' => 'token-secret-9876',
        'account_sid' => 'shop1', 'subdomain' => 'api.in.exotel.com', 'phone_number' => '080 4711 2345',
        'dlt_entity_id' => '1101234567890123456', 'dlt_template_id' => '1107000000000000001', 'sender_id' => 'shopin',
    ];

    /** @var array<int, array{url: string, data: array, method: string, auth: string}> */
    private array $calls = [];

    /** @var array<string, array<int, array{0: int, 1: array}>> answers queued per path end, used before the default */
    private array $queued = [];

    private int $n = 100;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'https://api.test']);
        ExotelSms::$retryWait = 0;
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(function ($r) {
            $url = strtok($r->url(), '?');
            $this->calls[] = ['url' => $url, 'data' => $r->data(), 'method' => $r->method(), 'auth' => $r->header('Authorization')[0] ?? ''];
            foreach ($this->queued as $end => $answers) {
                if (str_ends_with($url, $end) && $answers) {
                    [$status, $body] = array_shift($this->queued[$end]);

                    return Http::response($body, $status);
                }
            }

            return match (true) {
                str_ends_with($url, '/IncomingPhoneNumbers/08047112345.json') => Http::response(['IncomingPhoneNumber' => [
                    'Sid' => '08047112345', 'PhoneNumber' => '08047112345', 'FriendlyName' => 'Shop line', 'Capabilities' => ['Voice' => true, 'Sms' => true],
                ]]),
                str_ends_with($url, '/Sms/send.json') => Http::response(['SMSMessage' => ['Sid' => 'exo'.(++$this->n), 'Status' => 'queued']]),
                default => Http::response(['RestException' => ['Status' => 404, 'Message' => 'Not found']], 404),
            };
        });
    }

    private function outside(): static
    {
        Tenant::set(null);
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();

        return $this;
    }

    private function connect(array $more = []): ChannelConnection
    {
        $id = $this->api()->postJson('/api/v1/channels', $more + self::INPUT)->assertCreated()->json('data.id');

        return ChannelConnection::withoutGlobalScopes()->findOrFail($id);
    }

    private function hook(ChannelConnection $c, ?string $token = null): string
    {
        return '/api/v1/webhooks/channels/'.$c->id.'/exotel/'.($token ?? $c->secret('webhook_token'));
    }

    /** Exotel's "Passthru" / reply applet: a GET with the SMS in the query string. */
    private function incoming(ChannelConnection $c, array $q, ?string $token = null): TestResponse
    {
        return $this->outside()->get($this->hook($c, $token).'?'.http_build_query($q));
    }

    private function report(ChannelConnection $c, array $fields): TestResponse
    {
        return $this->outside()->call('POST', $this->hook($c), $fields, [], [], ['CONTENT_TYPE' => 'application/x-www-form-urlencoded']);
    }

    private function sent(): array
    {
        return collect($this->calls)->filter(fn ($x) => str_ends_with($x['url'], '/Sms/send.json'))->values()->all();
    }

    public function test_connect_checks_the_exophone_and_keeps_keys_secret(): void
    {
        $this->createTenant(connected: false);
        $c = $this->connect();

        $look = $this->calls[0];
        $this->assertSame(self::HOST.'/IncomingPhoneNumbers/08047112345.json', $look['url']);
        $this->assertSame('Basic '.base64_encode('key-1234567890:token-secret-9876'), $look['auth']);
        $this->assertSame('+918047112345', $c->external_id);
        $this->assertSame('Shop line', $c->name);
        $this->assertSame('exotel', SmsDriver::providerOf($c));
        $this->assertSame(['phone_number' => '+918047112345', 'provider' => 'exotel', 'dlt_entity_id' => '1101234567890123456',
            'dlt_template_id' => '1107000000000000001', 'sender_id' => 'SHOPIN'], $c->details);
        $this->assertSame(48, strlen($c->secret('webhook_token')));
        $this->assertStringNotContainsString('token-secret-9876', (string) $c->getRawOriginal('credentials'));

        $page = $this->api()->getJson('/api/v1/channels')->assertOk();
        $this->assertStringNotContainsString('token-secret-9876', $page->getContent());
        $this->assertStringNotContainsString('key-1234567890', $page->getContent());
        $row = $page->json('data.connections.0');
        $this->assertSame('https://api.test'.$this->hook($c), $row['webhook_url']);
        $this->assertSame('api.in.exotel.com', $row['credentials']['subdomain']);
        $this->assertSame('••••••••9876', $row['credentials']['api_token']);
        $this->assertArrayNotHasKey('auth_token', $row['credentials']);
    }

    public function test_connect_explains_what_is_wrong(): void
    {
        $this->createTenant(connected: false);
        $this->api()->postJson('/api/v1/channels', ['api_token' => null] + self::INPUT)->assertStatus(422)->assertJsonValidationErrors('api_token');
        $this->api()->postJson('/api/v1/channels', ['subdomain' => 'evil.example.com'] + self::INPUT)->assertStatus(422)->assertJsonValidationErrors('subdomain');
        $this->assertSame([], $this->calls, 'nothing is sent to a host that is not Exotel');

        $this->api()->postJson('/api/v1/channels', ['dlt_entity_id' => 'abc'] + self::INPUT)->assertStatus(422)->assertJsonPath('message', 'The DLT entity ID is a number of digits, as shown on your DLT portal.');

        $this->queued['/IncomingPhoneNumbers/08047112345.json'] = [[401, ['RestException' => ['Status' => 401, 'Message' => 'Authentication required']]]];
        $msg = $this->api()->postJson('/api/v1/channels', self::INPUT)->assertStatus(422)->json('message');
        $this->assertStringContainsString('doesn\'t accept this API key and API token', $msg);

        $this->api()->postJson('/api/v1/channels', ['phone_number' => '+91 80 4711 9999'] + self::INPUT)->assertStatus(422)
            ->assertJsonPath('message', 'The number +91 80 4711 9999 is not an ExoPhone of this Exotel account.');
        $both = collect($this->calls)->pluck('url')->filter(fn ($u) => str_contains($u, '4711999'))->values()->all();
        $this->assertSame([self::HOST.'/IncomingPhoneNumbers/%2B918047119999.json', self::HOST.'/IncomingPhoneNumbers/08047119999.json'], $both);
        $this->assertSame(0, ChannelConnection::withoutGlobalScopes()->where('status', 'connected')->count());

        // Twilio still needs its auth token; Exotel's keys are not asked for.
        $this->api()->postJson('/api/v1/channels', ['type' => 'sms', 'account_sid' => 'AC'.str_repeat('a', 32), 'phone_number' => '+15005550006'])
            ->assertStatus(422)->assertJsonValidationErrors('auth_token')->assertJsonMissingValidationErrors(['api_key', 'api_token']);
    }

    public function test_incoming_sms_reaches_the_inbox_and_replies_carry_the_dlt_fields(): void
    {
        $this->createTenant(connected: false);
        $known = Tenant::run($this->business->id, fn () => Contact::create(['name' => 'Known', 'country_code' => '91', 'phone' => '9876543210', 'wa_id' => '919876543210']));
        $c = $this->connect();
        $sms = ['SmsSid' => 'in1', 'From' => '09876543210', 'To' => '08047112345', 'Date' => '2026-12-18 10:00:00', 'Body' => 'Is my order ready?'];

        $this->incoming($c, $sms, str_repeat('x', 48))->assertNotFound();
        $this->incoming($c, ['AccountSid' => 'other'] + $sms)->assertStatus(401);
        $this->outside()->call('HEAD', $this->hook($c))->assertOk()->assertHeader('Content-Type', 'text/plain; charset=UTF-8');
        $this->assertSame(0, Message::withoutGlobalScopes()->count());

        $this->incoming($c, $sms)->assertOk()->assertContent('');
        $this->incoming($c, $sms)->assertOk(); // Exotel tried again
        $chat = Conversation::withoutGlobalScopes()->where('channel', 'sms')->sole();
        $this->assertSame($known->id, $chat->contact_id);
        $this->assertSame('Is my order ready?', Message::withoutGlobalScopes()->where('direction', 'inbound')->sole()->text);
        $this->assertNotNull($c->fresh()->last_inbound_at);

        $m = $this->api()->postJson("/api/v1/conversations/{$chat->id}/messages", ['type' => 'text', 'text' => 'Yes, it ships today'])->assertCreated()->json('data');
        $this->assertSame('sent', $m['status']);
        $send = $this->sent()[0];
        $this->assertSame(self::HOST.'/Sms/send.json', $send['url']);
        $this->assertSame('POST', $send['method']);
        $this->assertSame([
            'From' => 'SHOPIN', 'To' => '+919876543210', 'Body' => 'Yes, it ships today', 'StatusCallback' => 'https://api.test'.$this->hook($c),
            'DltEntityId' => '1101234567890123456', 'DltTemplateId' => '1107000000000000001',
        ], $send['data']);

        // Delivery reports: "sent" is Exotel's word for reached the phone.
        $this->report($c, ['SmsSid' => 'exo101', 'AccountSid' => 'shop1', 'To' => '09876543210', 'Status' => 'sent', 'DetailedStatus' => 'DELIVERED_TO_HANDSET', 'DetailedStatusCode' => '20005'])->assertOk();
        $this->assertSame('delivered', Message::withoutGlobalScopes()->findOrFail($m['id'])->status);

        $this->api()->postJson("/api/v1/conversations/{$chat->id}/messages", ['type' => 'text', 'text' => 'नमस्ते'])->assertCreated();
        $this->assertSame('unicode', $this->sent()[1]['data']['EncodingType']);
        $this->report($c, ['SmsSid' => 'exo102', 'Status' => 'failed-dnd', 'DetailedStatus' => 'FAILED_DND', 'DetailedStatusCode' => '30004'])->assertOk();
        $failed = Message::withoutGlobalScopes()->where('wamid', 'like', '%:exo102')->sole();
        $this->assertSame('failed', $failed->status);
        $this->assertSame('The SMS was not delivered: the number is on the Do Not Disturb list, which blocks promotional SMS (Exotel code 30004).', $failed->error_message);
        $this->assertSame(1, Contact::withoutGlobalScopes()->count(), 'a delivery report is not a message');
    }

    public function test_exotel_errors_fail_the_message_in_plain_words_and_busy_is_tried_again(): void
    {
        $this->createTenant(connected: false);
        $c = $this->connect(['sender_id' => null, 'dlt_template_id' => null]);
        $this->incoming($c, ['SmsSid' => 'in1', 'From' => '+919876543210', 'Body' => 'Hi'])->assertOk();
        $chat = Conversation::withoutGlobalScopes()->where('channel', 'sms')->sole();

        $this->queued['/Sms/send.json'] = [[429, []], [200, ['SMSMessage' => ['Sid' => 'exo-late']]]];
        $this->api()->postJson("/api/v1/conversations/{$chat->id}/messages", ['type' => 'text', 'text' => 'Hello'])->assertCreated()->assertJsonPath('data.status', 'sent');
        $this->assertCount(2, $this->sent());
        $first = $this->sent()[0]['data'];
        $this->assertSame('08047112345', $first['From'], 'without a sender ID the ExoPhone sends');
        $this->assertArrayNotHasKey('DltTemplateId', $first);

        $this->queued['/Sms/send.json'] = [[400, ['RestException' => ['Status' => 400, 'Message' => 'DLT template not matched']]]];
        $m = $this->api()->postJson("/api/v1/conversations/{$chat->id}/messages", ['type' => 'text', 'text' => 'Promo!'])->json('data');
        $this->assertSame('failed', $m['status']);
        $this->assertStringContainsString('Exotel rejected the SMS: DLT template not matched. Check the DLT entity ID', json_encode($m, JSON_UNESCAPED_SLASHES));
        $this->assertStringContainsString('DLT template not matched', (string) $c->fresh()->last_error);
    }

    public function test_settings_and_keys_can_be_changed_by_administrators_only(): void
    {
        $this->createTenant(connected: false);
        $c = $this->connect();
        $token = $c->secret('webhook_token');

        // DLT settings: saved as given, an empty sender ID clears it, no call to Exotel.
        $before = count($this->calls);
        $this->api()->patchJson('/api/v1/channels/'.$c->id, ['dlt_template_id' => '1107000000000000999', 'sender_id' => ''])->assertOk()
            ->assertJsonPath('data.details.dlt_template_id', '1107000000000000999')->assertJsonMissingPath('data.details.sender_id');
        $this->assertCount($before, $this->calls);
        $this->api()->patchJson('/api/v1/channels/'.$c->id, ['sender_id' => 'not valid!'])->assertStatus(422);

        // New API token: checked with Exotel, the webhook address stays the same. Twilio's keys don't apply.
        $this->api()->patchJson('/api/v1/channels/'.$c->id, ['api_token' => 'token-new-1111', 'auth_token' => 'ignored'])->assertOk()
            ->assertJsonPath('data.credentials.api_token', '••••••••1111')->assertJsonPath('data.webhook_url', 'https://api.test'.$this->hook($c));
        $c->refresh();
        $this->assertSame('token-new-1111', $c->secret('api_token'));
        $this->assertSame($token, $c->secret('webhook_token'));
        $this->assertSame('', $c->secret('auth_token'));
        $this->assertSame('Basic '.base64_encode('key-1234567890:token-new-1111'), end($this->calls)['auth']);

        // An agent can't change it, another workspace can't see it.
        $agent = User::create(['name' => 'Agent', 'email' => 'agent@example.com', 'password' => 'Password123', 'is_email_verified' => true]);
        BusinessUser::create(['business_id' => $this->business->id, 'user_id' => $agent->id, 'roles' => ['agent'], 'accepted_at' => now()]);
        $agent->update(['current_business_id' => $this->business->id]);
        $t = $agent->createToken('t');
        $t->accessToken->forceFill(['business_id' => $this->business->id])->save();
        $this->app['auth']->forgetGuards();
        $this->flushHeaders()->withHeaders(['Authorization' => 'Bearer '.$t->plainTextToken, 'Accept' => 'application/json'])->patchJson('/api/v1/channels/'.$c->id, ['sender_id' => 'HACKED'])->assertForbidden();

        $this->app['auth']->forgetGuards();
        $this->flushHeaders();
        $firstBusiness = $this->business;
        $this->createTenant(connected: false);
        $this->assertNotSame($firstBusiness->id, $this->business->id);
        $this->api()->patchJson('/api/v1/channels/'.$c->id, ['sender_id' => 'HACKED'])->assertNotFound();
        $this->assertSame('1107000000000000999', $c->fresh()->details['dlt_template_id']);
        $this->assertArrayNotHasKey('sender_id', $c->fresh()->details);
    }

    public function test_a_number_can_not_be_reached_by_another_route_or_after_disconnect(): void
    {
        $this->createTenant(connected: false);
        $c = $this->connect();
        // The Twilio address checks a signature made with the auth token, which an Exotel number doesn't have.
        $fields = ['MessageSid' => 'SM1', 'From' => '+919876543210', 'Body' => 'forged'];
        $this->outside()->call('POST', '/api/v1/webhooks/channels/'.$c->id, [], [], [],
            ['HTTP_X_TWILIO_SIGNATURE' => SmsDriver::signature('', 'https://api.test/api/v1/webhooks/channels/'.$c->id, $fields), 'CONTENT_TYPE' => 'application/x-www-form-urlencoded'],
            http_build_query($fields))->assertNotFound();

        // Another workspace's number with this token: unknown.
        $other = Tenant::run(Business::create(['name' => 'Other', 'owner_user_id' => $this->owner->id])->id, fn () => ChannelConnection::create([
            'type' => 'sms', 'external_id' => '+918000000000', 'name' => 'Other', 'status' => 'connected',
            'credentials' => ['provider' => 'exotel', 'account_sid' => 'other', 'webhook_token' => str_repeat('b', 48)], 'details' => ['provider' => 'exotel'],
        ]));
        $this->incoming($other, ['From' => '+919876543210', 'Body' => 'x'], $c->secret('webhook_token'))->assertNotFound();

        $token = $c->secret('webhook_token');
        $this->api()->deleteJson('/api/v1/channels/'.$c->id)->assertOk();
        $this->assertSame([], array_filter($this->calls, fn ($x) => $x['method'] !== 'GET'), 'nothing to unregister at Exotel');
        $this->incoming($c->fresh(), ['From' => '+919876543210', 'Body' => 'Anyone?'], $token)->assertNotFound();
        $this->assertSame(0, Message::withoutGlobalScopes()->count());
    }

    public function test_numbers_saved_before_exotel_stay_twilio(): void
    {
        $this->createTenant(connected: false);
        $old = Tenant::run($this->business->id, fn () => ChannelConnection::create([
            'type' => 'sms', 'external_id' => '+15005550006', 'name' => 'Old', 'status' => 'connected',
            'credentials' => ['account_sid' => 'AC'.str_repeat('a', 32), 'auth_token' => 'tok', 'number_sid' => 'PN1'], 'details' => ['phone_number' => '+15005550006'],
        ]));
        $this->assertSame('twilio', SmsDriver::providerOf($old));
        $row = $this->api()->getJson('/api/v1/channels')->assertOk()->json('data.connections.0');
        $this->assertSame('https://api.test/api/v1/webhooks/channels/'.$old->id, $row['webhook_url']);
        $this->assertSame(['account_sid', 'auth_token'], array_keys($row['credentials']));
        $this->outside()->get('/api/v1/webhooks/channels/'.$old->id.'/exotel/'.str_repeat('a', 48))->assertNotFound();
    }

    public function test_campaigns_on_an_exotel_number_stay_under_exotels_limit(): void
    {
        $this->createTenant();
        $exotel = $this->connect();
        $twilio = Tenant::run($this->business->id, fn () => ChannelConnection::create([
            'type' => 'sms', 'external_id' => '+15005550006', 'name' => 'US line', 'status' => 'connected',
            'credentials' => ['account_sid' => 'AC'.str_repeat('a', 32), 'auth_token' => 'tok', 'number_sid' => 'PN1'], 'details' => ['phone_number' => '+15005550006', 'provider' => 'twilio'],
        ]));
        $rows = collect($this->api()->getJson('/api/v1/campaigns/channels')->assertOk()->json('data'))->keyBy('key');
        $this->assertSame(ExotelSms::CAMPAIGN_RATE, $rows[$exotel->id]['rate_per_second']);
        $this->assertLessThanOrEqual(3, ExotelSms::CAMPAIGN_RATE, '200 requests a minute per Exotel account');
        $this->assertSame(10, $rows[$twilio->id]['rate_per_second']);

        Tenant::run($this->business->id, function () use ($exotel, $twilio) {
            $base = ['status' => 'draft', 'channel' => 'whatsapp'];
            $this->assertSame(ExotelSms::CAMPAIGN_RATE, CampaignDispatcher::chunkSizeFor(Campaign::create($base + ['name' => 'A', 'channel_connection_id' => $exotel->id])));
            $this->assertSame(10, CampaignDispatcher::chunkSizeFor(Campaign::create($base + ['name' => 'B', 'channel_connection_id' => $twilio->id])));
            // The slowest channel of the cascade sets the pace.
            $this->assertSame(ExotelSms::CAMPAIGN_RATE, CampaignDispatcher::chunkSizeFor(Campaign::create($base + ['name' => 'C', 'channel_connection_id' => $twilio->id, 'fallback_channels' => [$exotel->id]])));
        });
    }

    public function test_phone_numbers_from_exotel_become_international(): void
    {
        $this->assertSame('+919876543210', ExotelSms::international('09876543210'));
        $this->assertSame('+919876543210', ExotelSms::international('9876543210', '+918047112345'));
        $this->assertSame('+919876543210', ExotelSms::international('+91 98765 43210'));
        $this->assertSame('+6591234567', ExotelSms::international('006591234567'));
        $this->assertSame('+6591234567', ExotelSms::international('6591234567', '+6531234567'));
    }
}
