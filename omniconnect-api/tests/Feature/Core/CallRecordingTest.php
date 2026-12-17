<?php

namespace Tests\Feature\Core;

use App\Models\BusinessUser;
use App\Models\PhoneCall;
use App\Models\PhoneLine;
use App\Models\User;
use App\Services\Channels\SmsDriver;
use App\Support\Tenant;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;

/** Call recordings, the live call monitor with "end call", and the minutes used this month. */
class CallRecordingTest extends CoreTestCase
{
    private const SID = 'ACaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    /** @var list<array{method: string, url: string, data: array, auth: string}> */
    private array $twilio = [];

    private int $n = 0;

    private int $recordingStatus = 200;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'https://api.test']);
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(function ($r) {
            $url = strtok($r->url(), '?');
            $this->twilio[] = ['method' => $r->method(), 'url' => $url, 'data' => $r->method() === 'GET' ? [] : $r->data(), 'auth' => $r->header('Authorization')[0] ?? ''];

            return match (true) {
                str_ends_with($url, '.mp3') => Http::response($this->recordingStatus === 200 ? 'ID3-fake-audio' : ['message' => 'not found'], $this->recordingStatus, ['Content-Type' => 'audio/mpeg']),
                $r->method() === 'DELETE' => Http::response('', 204),
                str_ends_with($url, '/IncomingPhoneNumbers.json') => Http::response(['incoming_phone_numbers' => [['sid' => 'PN1', 'friendly_name' => 'Main', 'voice_url' => '', 'capabilities' => ['voice' => true]]]]),
                str_ends_with($url, '/Calls.json') => Http::response(['sid' => 'CA'.(++$this->n)]),
                default => Http::response(['sid' => 'X', 'status' => 'completed']),
            };
        });
        $this->createTenant();
    }

    private function bot(): string
    {
        return $this->api()->postJson('/api/v1/phone/voice-bots', ['name' => 'Reception', 'voice' => 'Polly.Joanna-Neural', 'greeting' => 'Hello, this is Core Biz.',
            'instructions' => 'Answer questions.'])->assertCreated()->json('data.id');
    }

    private function line(string $bot, bool $record): PhoneLine
    {
        $id = $this->api()->postJson('/api/v1/phone/lines', ['account_sid' => self::SID, 'auth_token' => 'tok', 'number' => '+1 415 555 0123', 'voice_bot_id' => $bot, 'record_calls' => $record])
            ->assertCreated()->assertJsonPath('data.record_calls', $record)->json('data.id');

        return PhoneLine::withoutGlobalScopes()->findOrFail($id);
    }

    private function fromTwilio(PhoneLine $line, string $path, array $fields, ?string $signature = null): TestResponse
    {
        Tenant::set(null);
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();
        $signature ??= SmsDriver::signature('tok', "https://api.test/api/v1/webhooks/phone/{$line->id}/$path", $fields);

        return $this->call('POST', "/api/v1/webhooks/phone/{$line->id}/$path", [], [], [], ['CONTENT_TYPE' => 'application/x-www-form-urlencoded', 'HTTP_X_TWILIO_SIGNATURE' => $signature], http_build_query($fields));
    }

    /** A second person in the same workspace with the given roles. */
    private function member(array $roles): string
    {
        $user = User::create(['name' => 'Member', 'email' => uniqid('m').'@example.com', 'password' => 'Password123', 'is_email_verified' => true]);
        BusinessUser::create(['business_id' => $this->business->id, 'user_id' => $user->id, 'roles' => $roles, 'accepted_at' => now()]);
        $t = $user->createToken('t');
        $t->accessToken->forceFill(['business_id' => $this->business->id])->save();

        return $t->plainTextToken;
    }

    private function as(string $token): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json']);
    }

    private function call_(PhoneLine $line, array $more = []): PhoneCall
    {
        return Tenant::run($line->business_id, fn () => PhoneCall::create($more + ['phone_line_id' => $line->id, 'direction' => 'inbound', 'from_number' => '+919876543210',
            'to_number' => $line->number, 'status' => 'in_progress', 'external_id' => 'CA'.uniqid()]));
    }

    public function test_a_recorded_line_records_calls_and_the_recording_is_played_through_us(): void
    {
        $line = $this->line($this->bot(), true);
        $xml = $this->fromTwilio($line, 'answer', ['CallSid' => 'CAin', 'From' => '+919876543210'])->assertOk()->getContent();
        $call = PhoneCall::withoutGlobalScopes()->firstOrFail();
        $this->assertStringContainsString('<Start><Recording channels="dual"', $xml);
        $this->assertStringContainsString("recordingStatusCallback=\"https://api.test/api/v1/webhooks/phone/{$line->id}/calls/{$call->id}/recording\"", $xml);
        $this->assertNotFalse(simplexml_load_string($xml));
        $this->assertSame('recording', $call->recording_status);

        // Twilio asks again about the same call: no second recording.
        $this->assertStringNotContainsString('<Recording', $this->fromTwilio($line, 'answer', ['CallSid' => 'CAin', 'From' => '+919876543210'])->getContent());

        $report = ['CallSid' => 'CAin', 'RecordingSid' => 'RE123', 'RecordingStatus' => 'completed', 'RecordingDuration' => '74', 'RecordingUrl' => 'https://api.twilio.com/x'];
        $this->fromTwilio($line, "calls/{$call->id}/recording", $report, 'forged')->assertUnauthorized();
        $this->fromTwilio($line, "calls/{$call->id}/recording", $report)->assertOk();
        $call->refresh();
        $this->assertSame(['completed', 'RE123', 74], [$call->recording_status, $call->recording_sid, $call->recording_seconds]);

        $show = $this->api()->getJson("/api/v1/phone/calls/{$call->id}")->assertOk()->assertJsonPath('data.recording', ['status' => 'completed', 'seconds' => 74]);
        $this->assertStringNotContainsString('RE123', $show->getContent());
        $this->assertStringNotContainsString('twilio.com', $show->getContent());

        $res = $this->api()->get("/api/v1/phone/calls/{$call->id}/recording")->assertOk();
        $this->assertSame('ID3-fake-audio', $res->streamedContent());
        $this->assertStringStartsWith('audio/mpeg', $res->headers->get('Content-Type'));
        $this->assertStringStartsWith('inline', $res->headers->get('Content-Disposition'));
        $fetch = collect($this->twilio)->last();
        $this->assertSame('https://api.twilio.com/2010-04-01/Accounts/'.self::SID.'/Recordings/RE123.mp3', $fetch['url']);
        $this->assertSame('Basic '.base64_encode(self::SID.':tok'), $fetch['auth']);
        $this->assertStringStartsWith('attachment', $this->api()->get("/api/v1/phone/calls/{$call->id}/recording?download=1")->headers->get('Content-Disposition'));

        // Any role that sees calls can listen; another workspace can't.
        $this->as($this->member(['operator']))->get("/api/v1/phone/calls/{$call->id}/recording")->assertOk();
        [$mine, $token] = [$this->business, $this->token];
        $this->createTenant();
        $this->as($this->token)->get("/api/v1/phone/calls/{$call->id}/recording")->assertNotFound();
        $this->as($this->token)->deleteJson("/api/v1/phone/calls/{$call->id}/recording")->assertNotFound();
        [$this->business, $this->token] = [$mine, $token];
    }

    public function test_nothing_is_recorded_while_the_switch_is_off_and_it_can_be_switched_on(): void
    {
        $line = $this->line($this->bot(), false);
        $this->assertStringNotContainsString('<Recording', $this->fromTwilio($line, 'answer', ['CallSid' => 'CA1', 'From' => '+919876543210'])->getContent());
        $call = PhoneCall::withoutGlobalScopes()->firstOrFail();
        $this->assertNull($call->recording_status);
        $this->as($this->token)->getJson("/api/v1/phone/calls/{$call->id}")->assertJsonPath('data.recording', null);
        $this->api()->get("/api/v1/phone/calls/{$call->id}/recording")->assertNotFound();

        $this->as($this->token)->patchJson("/api/v1/phone/lines/{$line->id}", ['record_calls' => true])->assertOk()->assertJsonPath('data.record_calls', true);
        $this->as($this->member(['automation_manager']))->patchJson("/api/v1/phone/lines/{$line->id}", ['record_calls' => false])->assertForbidden();

        // An outgoing call on the line is recorded from the moment it's answered.
        $out = $this->call_($line, ['direction' => 'outbound', 'status' => 'calling', 'voice_bot_id' => $call->voice_bot_id, 'from_number' => $line->number, 'to_number' => '+14155550100']);
        $this->assertStringContainsString('<Start><Recording', $this->fromTwilio($line->fresh(), "calls/{$out->id}/start", ['CallSid' => $out->external_id, 'AnsweredBy' => 'human'])->getContent());

        // Nobody spoke: Twilio reports the recording as absent.
        $this->fromTwilio($line, "calls/{$out->id}/recording", ['CallSid' => $out->external_id, 'RecordingSid' => 'RE9', 'RecordingStatus' => 'absent'])->assertOk();
        $this->assertSame('absent', $out->fresh()->recording_status);
    }

    public function test_an_administrator_deletes_a_recording_here_and_at_twilio(): void
    {
        $line = $this->line($this->bot(), true);
        $call = $this->call_($line, ['status' => 'completed', 'recording_status' => 'completed', 'recording_sid' => 'RE5', 'recording_seconds' => 30]);

        $this->as($this->member(['operator', 'automation_manager']))->deleteJson("/api/v1/phone/calls/{$call->id}/recording")->assertForbidden();
        $this->as($this->token)->deleteJson("/api/v1/phone/calls/{$call->id}/recording")->assertOk();
        $delete = collect($this->twilio)->last();
        $this->assertSame(['DELETE', 'https://api.twilio.com/2010-04-01/Accounts/'.self::SID.'/Recordings/RE5.json'], [$delete['method'], $delete['url']]);
        $this->assertSame(['deleted', null], [$call->fresh()->recording_status, $call->fresh()->recording_sid]);
        $this->api()->get("/api/v1/phone/calls/{$call->id}/recording")->assertNotFound();

        // A late report from Twilio doesn't bring it back.
        $this->fromTwilio($line, "calls/{$call->id}/recording", ['CallSid' => $call->external_id, 'RecordingSid' => 'RE5', 'RecordingStatus' => 'completed', 'RecordingDuration' => '30'])->assertOk();
        $this->assertSame('deleted', $call->fresh()->recording_status);

        // Removed in the Twilio console already: the call shows it's gone.
        $gone = $this->call_($line, ['status' => 'completed', 'recording_status' => 'completed', 'recording_sid' => 'RE6']);
        $this->recordingStatus = 404;
        $this->as($this->token)->get("/api/v1/phone/calls/{$gone->id}/recording")->assertNotFound();
        $this->assertSame('deleted', $gone->fresh()->recording_status);

        // Without the number's keys nothing can be fetched or deleted.
        $this->api()->deleteJson("/api/v1/phone/lines/{$line->id}")->assertOk();
        $kept = $this->call_($line, ['status' => 'completed', 'recording_status' => 'completed', 'recording_sid' => 'RE7']);
        $this->api()->get("/api/v1/phone/calls/{$kept->id}/recording")->assertStatus(409);
        $this->api()->deleteJson("/api/v1/phone/calls/{$kept->id}/recording")->assertStatus(409);
    }

    public function test_the_live_monitor_lists_calls_going_on_and_ends_one(): void
    {
        $line = $this->line($this->bot(), false);
        $live = $this->call_($line, ['answered_at' => now()->subMinute()]);
        $this->call_($line, ['status' => 'completed']);
        $this->call_($line, ['status' => 'calling', 'external_id' => 'CAold', 'created_at' => now()->subHours(5)]);
        // Another workspace's call is never shown.
        [$mine, $token] = [$this->business, $this->token];
        $this->createTenant();
        $theirs = Tenant::run($this->business->id, fn () => PhoneCall::create(['direction' => 'inbound', 'from_number' => '+15550001111', 'to_number' => '+15550002222', 'status' => 'in_progress']));
        [$this->business, $this->token] = [$mine, $token];

        $this->as($this->token)->getJson('/api/v1/phone/calls/live')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $live->id)
            ->assertJsonPath('data.0.number', '+919876543210')->assertJsonPath('data.0.line.number', '+14155550123');

        // Numbers are masked like in the call list.
        $this->business->update(['phone_masking_enabled' => true]);
        $operator = $this->member(['operator']);
        $this->assertStringNotContainsString('9876543210', $this->as($operator)->getJson('/api/v1/phone/calls/live')->assertOk()->getContent());
        $this->as($operator)->postJson("/api/v1/phone/calls/{$live->id}/end")->assertForbidden();
        $this->as($this->token)->postJson("/api/v1/phone/calls/{$theirs->id}/end")->assertNotFound();

        $this->as($this->member(['automation_manager']))->postJson("/api/v1/phone/calls/{$live->id}/end")->assertOk();
        $hangup = collect($this->twilio)->last();
        $this->assertSame('https://api.twilio.com/2010-04-01/Accounts/'.self::SID."/Calls/{$live->external_id}.json", $hangup['url']);
        $this->assertSame(['Status' => 'completed'], $hangup['data']);
        $this->assertSame('ended_here', $live->fresh()->end_reason);

        // Twilio's report closes it; ending it again is refused.
        $this->fromTwilio($line, 'status', ['CallSid' => $live->external_id, 'CallStatus' => 'completed', 'CallDuration' => '75'])->assertOk();
        $this->as($this->token)->getJson('/api/v1/phone/calls/live')->assertJsonCount(0, 'data');
        $this->as($this->token)->postJson("/api/v1/phone/calls/{$live->id}/end")->assertStatus(409);
    }

    public function test_minutes_used_this_month_are_rounded_up_per_call_like_twilio_bills(): void
    {
        $line = $this->line($this->bot(), false);
        $this->call_($line, ['status' => 'completed', 'duration_seconds' => 61]);
        $this->call_($line, ['status' => 'completed', 'duration_seconds' => 120]);
        $this->call_($line, ['status' => 'completed', 'direction' => 'outbound', 'duration_seconds' => 5]);
        $this->call_($line, ['status' => 'no_answer', 'direction' => 'outbound', 'duration_seconds' => 0]);
        $this->call_($line, ['status' => 'completed', 'duration_seconds' => 600, 'created_at' => now()->subMonthNoOverflow()->startOfMonth()]);
        [$mine, $token] = [$this->business, $this->token];
        $this->createTenant();
        Tenant::run($this->business->id, fn () => PhoneCall::create(['direction' => 'inbound', 'from_number' => '+1', 'to_number' => '+2', 'status' => 'completed', 'duration_seconds' => 900]));
        [$this->business, $this->token] = [$mine, $token];

        $this->as($this->member(['dashboard_viewer']))->getJson('/api/v1/phone/usage')->assertOk()
            ->assertJsonPath('data.month', now()->format('Y-m'))
            ->assertJsonPath('data.minutes', 5)->assertJsonPath('data.inbound_minutes', 4)->assertJsonPath('data.outbound_minutes', 1)
            ->assertJsonPath('data.calls', 3)->assertJsonPath('data.limit', null)
            ->assertJsonPath('data.lines.0', ['id' => $line->id, 'name' => 'Main', 'number' => '+14155550123', 'inbound_minutes' => 4, 'outbound_minutes' => 1, 'minutes' => 5, 'calls' => 3]);
    }
}
