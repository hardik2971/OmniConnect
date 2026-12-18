<?php

namespace Tests\Feature\Growth;

use App\Models\BusinessHours;
use App\Models\BusinessUser;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Notification;
use App\Models\PhoneCall;
use App\Models\PhoneLine;
use App\Models\User;
use App\Support\Tenant;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Core\CoreTestCase;

/** Exotel as a provider of phone lines: connect, click-to-call, incoming calls through App Bazaar, reports, and what it can't do. */
class ExotelCallsTest extends CoreTestCase
{
    private const EXOPHONE = '+918047112345';

    /** @var list<array{method: string, url: string, data: array, auth: string}> */
    private array $sent = [];

    /** ExoPhones in the fake account, as Exotel's v1 knows them (0 + 10 digits; the +91 form answers 404, like the real account). */
    private array $exophones = ['08047112345' => ['Sid' => '08047112345', 'PhoneNumber' => '08047112345', 'FriendlyName' => 'Sales line', 'Capabilities' => ['Voice' => true, 'Sms' => true]]];

    /** The v2_beta ExoPhones list; null = 404, as on the real account. */
    private ?array $v2 = null;

    private int $connectStatus = 200;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'https://api.test']);
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(function ($r) {
            $url = strtok($r->url(), '?');
            $this->sent[] = ['method' => $r->method(), 'url' => $url, 'data' => $r->method() === 'GET' ? [] : $r->data(), 'auth' => $r->header('Authorization')[0] ?? ''];

            return match (true) {
                str_contains($url, '/v2_beta/Accounts/') && str_ends_with($url, '/IncomingPhoneNumbers') => $this->v2 === null
                    ? Http::response(['RestException' => ['Status' => 404, 'Message' => 'Not found']], 404) : Http::response(['incoming_phone_numbers' => $this->v2, 'next_page_uri' => null]),
                (bool) preg_match('#/v1/Accounts/[^/]+/IncomingPhoneNumbers/([^/]+)\.json$#', $url, $m) => isset($this->exophones[urldecode($m[1])])
                    ? Http::response(['IncomingPhoneNumber' => $this->exophones[urldecode($m[1])]]) : Http::response(['RestException' => ['Status' => 404, 'Message' => 'Not found']], 404),
                str_ends_with($url, '/Calls/connect.json') => $this->connectStatus === 200
                    ? Http::response(['Call' => ['Sid' => 'exo-sid-1', 'Status' => 'in-progress', 'Direction' => 'outbound-api']])
                    : Http::response(['RestException' => ['Status' => $this->connectStatus, 'Message' => 'From number is not verified']], $this->connectStatus),
                str_starts_with($url, 'https://recordings.exotel.com/') => Http::response('ID3-exotel-audio', 200, ['Content-Type' => 'audio/mpeg']),
                str_ends_with($url, '/IncomingPhoneNumbers.json') => Http::response(['incoming_phone_numbers' => [['sid' => 'PN1', 'friendly_name' => 'Main', 'voice_url' => '', 'capabilities' => ['voice' => true]]]]),
                default => Http::response(['sid' => 'X']),
            };
        });
        $this->createTenant();
    }

    // ---- helpers -------------------------------------------------------------------------

    private function as(string $token): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json']);
    }

    private function connectBody(array $more = []): array
    {
        return array_merge(['provider' => 'exotel', 'api_key' => 'key123', 'api_token' => 'secret-token', 'account_sid' => 'acme1', 'subdomain' => 'api.in.exotel.com',
            'number' => '080 4711 2345', 'name' => 'Sales'], $more);
    }

    private function line(array $more = []): PhoneLine
    {
        $id = $this->as($this->token)->postJson('/api/v1/phone/lines', $this->connectBody($more))->assertCreated()->json('data.id');

        return PhoneLine::withoutGlobalScopes()->findOrFail($id);
    }

    /** @return array{0: User, 1: string} */
    private function member(array $roles, ?array $access = null, ?string $phone = null, ?string $businessId = null): array
    {
        $user = User::create(['name' => 'Agent '.uniqid(), 'email' => uniqid('a').'@example.com', 'password' => 'Password123', 'is_email_verified' => true, 'phone_number' => $phone]);
        $businessId ??= $this->business->id;
        BusinessUser::create(['business_id' => $businessId, 'user_id' => $user->id, 'roles' => $roles, 'channel_access' => $access, 'accepted_at' => now(), 'is_active' => true]);
        $t = $user->createToken('test');
        $t->accessToken->forceFill(['business_id' => $businessId])->save();

        return [$user, $t->plainTextToken];
    }

    private function hook(PhoneLine $line, string $step, array $fields = [], string $method = 'GET', ?string $token = null): TestResponse
    {
        $url = "/api/v1/webhooks/exotel/{$line->id}/".($token ?? $line->secret('webhook_token'))."/$step";
        Tenant::set(null);

        return $method === 'GET' ? $this->get($url.'?'.http_build_query($fields)) : $this->postJson($url, $fields);
    }

    private function contact(string $waId = '919812345678', string $name = 'Asha'): Contact
    {
        return Tenant::run($this->business->id, fn () => Contact::create(['name' => $name, 'wa_id' => $waId]));
    }

    private function exotelRequests(string $suffix): array
    {
        return array_values(array_filter($this->sent, fn ($s) => str_ends_with($s['url'], $suffix)));
    }

    // ---- connecting ----------------------------------------------------------------------

    public function test_an_exophone_is_checked_with_exotel_and_saved_with_its_keys_encrypted(): void
    {
        $res = $this->as($this->token)->postJson('/api/v1/phone/lines', $this->connectBody(['forward_numbers' => ['98123 45678'], 'record_calls' => true]))->assertCreated()
            ->assertJsonPath('data.provider', 'exotel')->assertJsonPath('data.number', self::EXOPHONE)->assertJsonPath('data.record_calls', true)
            ->assertJsonPath('data.settings.forward_numbers', ['+919812345678'])->assertJsonPath('data.is_answering', true);
        $line = PhoneLine::withoutGlobalScopes()->findOrFail($res->json('data.id'));
        $token = $line->secret('webhook_token');
        $this->assertSame(48, strlen($token));
        $this->assertSame("https://api.test/api/v1/webhooks/exotel/{$line->id}/$token/passthru", $res->json('data.exotel.passthru_url'));
        $this->assertSame("https://api.test/api/v1/webhooks/exotel/{$line->id}/$token/connect", $res->json('data.exotel.connect_url'));
        $this->assertArrayNotHasKey('credentials', $res->json('data'));
        $this->assertStringNotContainsString('secret-token', (string) DB::table('phone_lines')->where('id', $line->id)->value('credentials'));

        // Looked up per number in v1, as typed (0…) first.
        $check = $this->exotelRequests('/IncomingPhoneNumbers/08047112345.json')[0];
        $this->assertSame('https://api.in.exotel.com/v1/Accounts/acme1/IncomingPhoneNumbers/08047112345.json', $check['url']);
        $this->assertSame('Sales', $line->name);
        $this->assertSame('Basic '.base64_encode('key123:secret-token'), $check['auth']);
    }

    public function test_connecting_fails_clearly_when_the_number_or_the_keys_are_wrong(): void
    {
        $this->exophones = ['08000000000' => ['Sid' => '08000000000', 'PhoneNumber' => '08000000000']];
        $this->as($this->token)->postJson('/api/v1/phone/lines', $this->connectBody())->assertStatus(422)
            ->assertJsonPath('message', 'The number +918047112345 is not an ExoPhone of this Exotel account.');
        $this->as($this->token)->postJson('/api/v1/phone/lines', $this->connectBody(['subdomain' => 'evil.example.com']))->assertStatus(422)->assertJsonValidationErrors('subdomain');
        $this->as($this->token)->postJson('/api/v1/phone/lines', $this->connectBody(['voice_bot_id' => '00000000-0000-0000-0000-000000000000']))->assertStatus(422)->assertJsonValidationErrors('voice_bot_id');

        Http::swap(new Factory);
        Http::fake(['*' => Http::response(['RestException' => ['Status' => 401, 'Message' => 'Authentication failed']], 401)]);
        $this->as($this->token)->postJson('/api/v1/phone/lines', $this->connectBody())->assertStatus(422)
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'doesn\'t accept this API key and API token'));
        $this->assertSame(0, PhoneLine::withoutGlobalScopes()->count());
    }

    public function test_the_exophone_is_found_in_its_other_form_and_in_the_v2_list_as_a_last_resort(): void
    {
        // Typed with +91: that form is 404 at Exotel, the 0… form is found.
        $this->as($this->token)->postJson('/api/v1/phone/lines', $this->connectBody(['number' => '+91 80471 12345', 'name' => null]))->assertCreated()
            ->assertJsonPath('data.number', self::EXOPHONE)->assertJsonPath('data.name', 'Sales line');
        $this->assertSame(['https://api.in.exotel.com/v1/Accounts/acme1/IncomingPhoneNumbers/%2B918047112345.json', 'https://api.in.exotel.com/v1/Accounts/acme1/IncomingPhoneNumbers/08047112345.json'],
            array_column($this->exotelRequests('.json'), 'url'));
        $this->assertCount(0, $this->exotelRequests('/IncomingPhoneNumbers'), 'v2_beta is not asked when v1 finds the number');

        // Not in v1 under either form: the v2_beta list is the fallback.
        $this->exophones = [];
        $this->v2 = [['sid' => 'EXO7', 'phone_number' => '+918047177777', 'friendly_name' => 'Support', 'capabilities' => ['voice' => true]]];
        $this->as($this->token)->postJson('/api/v1/phone/lines', $this->connectBody(['number' => '08047177777', 'name' => null]))->assertCreated()
            ->assertJsonPath('data.name', 'Support');
        $this->v2 = [['sid' => 'EXO8', 'phone_number' => '+918047188888', 'capabilities' => ['voice' => false]]];
        $this->as($this->token)->postJson('/api/v1/phone/lines', $this->connectBody(['number' => '08047188888']))->assertStatus(422)
            ->assertJsonPath('message', 'The number +918047188888 can\'t make or take calls.');
    }

    public function test_existing_and_twilio_lines_stay_twilio(): void
    {
        $old = Tenant::run($this->business->id, fn () => PhoneLine::create(['number' => '+14155550100', 'name' => 'Old', 'status' => 'connected']));
        $this->assertSame('twilio', $old->fresh()->provider);
        $id = $this->as($this->token)->postJson('/api/v1/phone/lines', ['account_sid' => 'AC'.str_repeat('a', 32), 'auth_token' => 'tok', 'number' => '+1 415 555 0123'])
            ->assertCreated()->assertJsonPath('data.provider', 'twilio')->assertJsonMissingPath('data.exotel')->json('data.id');
        $this->assertFalse(PhoneLine::withoutGlobalScopes()->find($id)->isExotel());
    }

    // ---- click-to-call -------------------------------------------------------------------

    public function test_click_to_call_rings_the_agent_then_the_customer_and_logs_the_call(): void
    {
        $line = $this->line(['record_calls' => true]);
        $contact = $this->contact();
        $this->as($this->token)->postJson('/api/v1/phone/calls/connect', ['phone_line_id' => $line->id, 'contact_id' => $contact->id])->assertStatus(422)
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'Add your own phone number in your profile'));

        $this->owner->update(['phone_number' => '09876500000']);
        $res = $this->as($this->token)->postJson('/api/v1/phone/calls/connect', ['phone_line_id' => $line->id, 'contact_id' => $contact->id])->assertCreated()
            ->assertJsonPath('data.status', 'calling')->assertJsonPath('data.direction', 'outbound')->assertJsonPath('data.provider', 'exotel')
            ->assertJsonPath('data.contact.id', $contact->id)->assertJsonPath('data.agent.id', $this->owner->id)->assertJsonPath('data.is_test', false);
        $call = PhoneCall::withoutGlobalScopes()->findOrFail($res->json('data.id'));
        $this->assertSame(['exo-sid-1', '+919812345678', self::EXOPHONE], [$call->external_id, $call->to_number, $call->from_number]);

        $sent = $this->exotelRequests('/Calls/connect.json')[0];
        $this->assertSame('https://api.in.exotel.com/v1/Accounts/acme1/Calls/connect.json', $sent['url']);
        $this->assertSame('Basic '.base64_encode('key123:secret-token'), $sent['auth']);
        $this->assertSame(['+919876500000', '+919812345678', self::EXOPHONE, 'true', $call->id, 'application/json', ['terminal', 'answered']],
            [$sent['data']['From'], $sent['data']['To'], $sent['data']['CallerId'], $sent['data']['Record'], $sent['data']['CustomField'], $sent['data']['StatusCallbackContentType'], $sent['data']['StatusCallbackEvents']]);
        $this->assertSame("https://api.test/api/v1/webhooks/exotel/{$line->id}/".$line->secret('webhook_token').'/status', $sent['data']['StatusCallback']);
        $this->assertSame('dual', $sent['data']['RecordingChannels']);

        // Exotel refuses RecordingChannels on a call that isn't recorded, so it is only sent when recording.
        $line->update(['record_calls' => false]);
        $this->as($this->token)->postJson('/api/v1/phone/calls/connect', ['phone_line_id' => $line->id, 'contact_id' => $contact->id])->assertCreated();
        $sent = $this->exotelRequests('/Calls/connect.json')[1];
        $this->assertSame('false', $sent['data']['Record']);
        $this->assertArrayNotHasKey('RecordingChannels', $sent['data']);

        // A plain number works too, and a refusal from Exotel marks the call failed.
        $this->connectStatus = 400;
        $this->as($this->token)->postJson('/api/v1/phone/calls/connect', ['phone_line_id' => $line->id, 'to' => '+91 99999 11111'])->assertStatus(422)
            ->assertJsonPath('message', 'Exotel: From number is not verified.');
        $this->assertSame('failed', PhoneCall::withoutGlobalScopes()->where('to_number', '+919999911111')->value('status'));
    }

    public function test_click_to_call_respects_roles_chat_access_and_twilio_lines(): void
    {
        $line = $this->line();
        $contact = $this->contact();
        $chat = Tenant::run($this->business->id, fn () => Conversation::create(['contact_id' => $contact->id, 'channel' => 'whatsapp', 'status' => 'open', 'last_message_at' => now()]));
        [, $viewer] = $this->member(['dashboard_viewer'], null, '+919800000001');
        $this->as($viewer)->postJson('/api/v1/phone/calls/connect', ['phone_line_id' => $line->id, 'contact_id' => $contact->id])->assertForbidden();
        [, $limited] = $this->member(['operator'], ['webchat'], '+919800000002');
        $this->as($limited)->postJson('/api/v1/phone/calls/connect', ['phone_line_id' => $line->id, 'conversation_id' => $chat->id])->assertNotFound();
        [, $agent] = $this->member(['operator'], null, '+919800000003');
        $this->as($agent)->postJson('/api/v1/phone/calls/connect', ['phone_line_id' => $line->id, 'conversation_id' => $chat->id])->assertCreated()
            ->assertJsonPath('data.contact.id', $contact->id);

        $twilio = Tenant::run($this->business->id, fn () => PhoneLine::create(['number' => '+14155550100', 'name' => 'US', 'status' => 'connected']));
        $this->as($agent)->postJson('/api/v1/phone/calls/connect', ['phone_line_id' => $twilio->id, 'to' => '+919812345678'])->assertStatus(422);
        $this->assertCount(1, $this->exotelRequests('/Calls/connect.json'));
    }

    public function test_the_status_callback_ends_the_call_counts_minutes_and_passes_the_recording_on(): void
    {
        $line = $this->line(['record_calls' => true]);
        $this->owner->update(['phone_number' => '+919876500000']);
        $id = $this->as($this->token)->postJson('/api/v1/phone/calls/connect', ['phone_line_id' => $line->id, 'to' => '+919812345678'])->assertCreated()->json('data.id');

        $this->hook($line, 'status', ['CallSid' => 'exo-sid-1', 'Status' => 'completed', 'CustomField' => $id], 'POST', str_repeat('x', 48))->assertNotFound();
        $this->hook($line, 'status', ['CallSid' => 'exo-sid-1', 'AccountSid' => 'someone-else', 'Status' => 'completed', 'CustomField' => $id], 'POST')->assertForbidden();
        $this->hook($line, 'status', ['CallSid' => 'exo-sid-1', 'EventType' => 'answered', 'Status' => 'in-progress', 'CustomField' => $id], 'POST')->assertOk();
        $this->assertSame('in_progress', PhoneCall::withoutGlobalScopes()->find($id)->status);
        $this->hook($line, 'status', ['CallSid' => 'exo-sid-1', 'EventType' => 'terminal', 'Status' => 'completed', 'ConversationDuration' => 125, 'CustomField' => $id,
            'RecordingUrl' => 'https://recordings.exotel.com/exotelrecordings/acme1/exo-sid-1.mp3', 'Legs' => [['OnCallDuration' => 140, 'Status' => 'completed']]], 'POST')->assertOk();

        $call = PhoneCall::withoutGlobalScopes()->find($id);
        $this->assertSame(['completed', 125, 'completed'], [$call->status, $call->duration_seconds, $call->recording_status]);
        $this->assertStringNotContainsString('recordings.exotel.com', (string) DB::table('phone_calls')->where('id', $id)->value('recording_url'));
        $show = $this->as($this->token)->getJson("/api/v1/phone/calls/{$id}")->assertOk()->assertJsonPath('data.recording.status', 'completed');
        $this->assertStringNotContainsString('exotel.com', $show->getContent());
        $this->as($this->token)->getJson('/api/v1/phone/usage')->assertOk()->assertJsonPath('data.minutes', 3)->assertJsonPath('data.outbound_minutes', 3);

        $audio = $this->as($this->token)->get("/api/v1/phone/calls/{$id}/recording")->assertOk();
        $this->assertSame('ID3-exotel-audio', $audio->streamedContent());
        $fetch = $this->exotelRequests('/exo-sid-1.mp3')[0];
        $this->assertSame('Basic '.base64_encode('key123:secret-token'), $fetch['auth']);

        // Deleting forgets the recording here (Exotel has no API to delete it there).
        $this->as($this->token)->deleteJson("/api/v1/phone/calls/{$id}/recording")->assertOk();
        $this->assertSame(['deleted', null], [PhoneCall::withoutGlobalScopes()->find($id)->recording_status, PhoneCall::withoutGlobalScopes()->find($id)->recording_url]);
        $this->as($this->token)->get("/api/v1/phone/calls/{$id}/recording")->assertNotFound();
    }

    // ---- incoming calls ------------------------------------------------------------------

    public function test_an_incoming_call_is_logged_rings_the_chosen_phones_and_gets_its_outcome(): void
    {
        [$agent] = $this->member(['operator'], null, '09811122233');
        [$away] = $this->member(['operator'], null, null);
        $line = $this->line(['forward_numbers' => ['+919800000009'], 'forward_user_ids' => [$agent->id, $away->id], 'record_calls' => true]);

        $this->hook($line, 'passthru', ['CallSid' => 'in-1', 'CallFrom' => '09812345678', 'CallTo' => '08047112345', 'Direction' => 'incoming'])->assertOk();
        $call = PhoneCall::withoutGlobalScopes()->where('external_id', 'in-1')->firstOrFail();
        $this->assertSame(['inbound', 'calling', '+919812345678', self::EXOPHONE], [$call->direction, $call->status, $call->from_number, $call->to_number]);
        $this->assertSame('919812345678', Contact::withoutGlobalScopes()->find($call->contact_id)->wa_id);
        $this->assertSame(1, Notification::withoutGlobalScopes()->where('type', 'call')->where('user_id', $agent->id)->count());
        // Exotel asking twice about the same call adds nothing.
        $this->hook($line, 'passthru', ['CallSid' => 'in-1', 'CallFrom' => '09812345678', 'CallTo' => '08047112345'])->assertOk();
        $this->assertSame(1, PhoneCall::withoutGlobalScopes()->count());
        // Another ExoPhone's calls are refused.
        $this->hook($line, 'passthru', ['CallSid' => 'in-2', 'CallFrom' => '09812345678', 'CallTo' => '08000000000'])->assertForbidden();

        $this->hook($line, 'connect', ['CallSid' => 'in-1', 'CallFrom' => '09812345678'])->assertOk()
            ->assertJsonPath('destination.numbers', ['+919800000009', '+919811122233'])->assertJsonPath('record', true)->assertJsonPath('recording_channels', 'dual');

        $this->hook($line, 'passthru', ['CallSid' => 'in-1', 'CallFrom' => '09812345678', 'CallTo' => '08047112345', 'DialCallStatus' => 'completed', 'DialCallDuration' => '65',
            'CallType' => 'completed', 'RecordingUrl' => 'https://recordings.exotel.com/exotelrecordings/acme1/in-1.mp3'])->assertOk();
        $call->refresh();
        $this->assertSame(['completed', 65, 'completed'], [$call->status, $call->duration_seconds, $call->recording_status]);
        $this->as($this->token)->getJson('/api/v1/phone/usage')->assertOk()->assertJsonPath('data.inbound_minutes', 2);

        // Nobody picked up.
        $this->hook($line, 'passthru', ['CallSid' => 'in-3', 'CallFrom' => '09812345678', 'CallTo' => '08047112345'])->assertOk();
        $this->hook($line, 'passthru', ['CallSid' => 'in-3', 'DialCallStatus' => 'no-answer', 'DialCallDuration' => '0', 'CallType' => 'incomplete',
            'RecordingUrl' => 'https://evil.example.com/in-3.mp3'])->assertOk();
        $this->assertNull(PhoneCall::withoutGlobalScopes()->where('external_id', 'in-3')->value('recording_status')); // an address outside Exotel is never kept
        $this->assertSame('no_answer', PhoneCall::withoutGlobalScopes()->where('external_id', 'in-3')->value('status'));
    }

    public function test_the_ring_list_follows_business_hours_and_is_empty_without_people(): void
    {
        $line = $this->line();
        $this->hook($line, 'connect', ['CallSid' => 'c1'])->assertNotFound();
        $this->as($this->token)->patchJson("/api/v1/phone/lines/{$line->id}", ['forward_numbers' => ['+919800000009'], 'business_hours_only' => true])->assertOk()
            ->assertJsonPath('data.settings.business_hours_only', true);
        $closed = collect(['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'])->map(fn ($d) => ['day' => $d, 'enabled' => false, 'start' => '09:00', 'end' => '18:00'])->all();
        Tenant::run($this->business->id, fn () => BusinessHours::create(['working_hours_config' => ['timezone' => 'Asia/Kolkata', 'enabled' => true, 'days' => $closed]]));
        $this->hook($line, 'connect', ['CallSid' => 'c1'])->assertNotFound();
        $this->as($this->token)->patchJson("/api/v1/phone/lines/{$line->id}", ['business_hours_only' => false])->assertOk();
        $this->hook($line, 'connect', ['CallSid' => 'c1'])->assertOk()->assertJsonPath('destination.numbers', ['+919800000009']);
    }

    // ---- what Exotel can't do ------------------------------------------------------------

    public function test_twilio_only_features_are_refused_for_exotel_lines(): void
    {
        $line = $this->line();
        $bot = $this->as($this->token)->postJson('/api/v1/phone/voice-bots', ['name' => 'Reception', 'voice' => 'Polly.Joanna-Neural', 'greeting' => 'Hello.', 'instructions' => 'Answer.'])
            ->assertCreated()->json('data.id');
        $this->as($this->token)->patchJson("/api/v1/phone/lines/{$line->id}", ['voice_bot_id' => $bot])->assertStatus(422)->assertJsonValidationErrors('voice_bot_id');
        $this->as($this->token)->postJson('/api/v1/phone/calls', ['phone_line_id' => $line->id, 'voice_bot_id' => $bot, 'to' => '+919812345678'])->assertStatus(422)
            ->assertJsonPath('message', PhoneLine::EXOTEL_ONLY_CALLS);
        $this->contact();
        $this->as($this->token)->postJson('/api/v1/phone/campaigns', ['name' => 'Calls', 'voice_bot_id' => $bot, 'phone_line_id' => $line->id, 'opening' => 'Hello there.',
            'call_from' => '10:00', 'call_to' => '18:00', 'call_days' => [1, 2], 'consent' => true, 'audience_type' => 'all_contacts'])->assertStatus(422)->assertJsonValidationErrors('phone_line_id');
        $flow = $this->as($this->token)->postJson('/api/v1/bot/flows', ['name' => 'Menu', 'trigger_type' => 'phone_call', 'voice' => 'Polly.Amy-Neural'])->assertCreated()->json('data.id');
        $this->as($this->token)->putJson("/api/v1/bot/flows/{$flow}/phone-lines", ['phone_line_ids' => [$line->id]])->assertStatus(422);
        $this->assertNull($line->fresh()->bot_flow_id);

        $this->owner->update(['phone_number' => '+919876500000']);
        $id = $this->as($this->token)->postJson('/api/v1/phone/calls/connect', ['phone_line_id' => $line->id, 'to' => '+919812345678'])->assertCreated()->json('data.id');
        $this->as($this->token)->postJson("/api/v1/phone/calls/{$id}/end")->assertStatus(422);
        // Twilio's addresses don't answer for an Exotel line (it has no Twilio token to check a signature with).
        $this->post("/api/v1/webhooks/phone/{$line->id}/answer", ['CallSid' => 'CA1', 'From' => '+919812345678'])->assertNotFound();
        $this->assertCount(0, array_filter($this->sent, fn ($s) => str_contains($s['url'], 'twilio.com')));
    }

    public function test_other_workspaces_and_roles_cannot_reach_the_line_or_its_addresses(): void
    {
        $line = $this->line();
        [, $manager] = $this->member(['automation_manager']);
        $this->as($manager)->getJson('/api/v1/phone/lines')->assertOk()->assertJsonPath('data.0.provider', 'exotel')->assertJsonMissingPath('data.0.exotel');
        $this->as($manager)->patchJson("/api/v1/phone/lines/{$line->id}", ['forward_numbers' => []])->assertForbidden();
        // Operators see the numbers to call from, without the addresses.
        [, $operator] = $this->member(['operator']);
        $this->as($operator)->getJson('/api/v1/phone/lines')->assertOk()->assertJsonPath('data.0.id', $line->id)->assertJsonMissingPath('data.0.exotel');

        $firstOwner = $this->owner;
        $this->createTenant();
        $this->as($this->token)->getJson('/api/v1/phone/lines')->assertOk()->assertJsonCount(0, 'data');
        $this->as($this->token)->patchJson("/api/v1/phone/lines/{$line->id}", ['name' => 'Mine'])->assertNotFound();
        $this->as($this->token)->getJson('/api/v1/phone/calls')->assertOk()->assertJsonCount(0, 'data');
        // The same ExoPhone is taken by the first workspace.
        $this->as($this->token)->postJson('/api/v1/phone/lines', $this->connectBody())->assertStatus(409);
        $this->exophones['08047199999'] = ['Sid' => '08047199999', 'PhoneNumber' => '08047199999'];
        $mine = $this->line(['number' => '+918047199999']);
        // Teammates of another workspace can't be rung.
        $this->as($this->token)->patchJson("/api/v1/phone/lines/{$mine->id}", ['forward_user_ids' => [$firstOwner->id]])->assertStatus(422)->assertJsonValidationErrors('forward_user_ids.0');
        // One line's token doesn't open another line's addresses.
        $this->hook($mine, 'connect', [], 'GET', $line->secret('webhook_token'))->assertNotFound();
        $this->hook($line, 'passthru', ['CallSid' => 'x'], 'GET', $mine->secret('webhook_token'))->assertNotFound();
        $this->assertSame(0, PhoneCall::withoutGlobalScopes()->count());
    }
}
