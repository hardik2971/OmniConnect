<?php

namespace Tests\Feature\Core;

use App\Models\Call;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\PhoneCall;
use App\Models\PhoneLine;
use App\Models\VoiceCampaign;
use App\Models\VoiceCampaignContact;
use App\Services\Channels\SmsDriver;
use App\Services\Subscriptions\EntitlementService;
use App\Support\Tenant;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

class PhoneTest extends CoreTestCase
{
    private const SID = 'ACaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    /** @var array<int, array{url: string, data: array}> */
    private array $twilio = [];

    private array $ai = [];

    private string $says = 'We open at nine.';

    private bool $aiDown = false;

    private bool $twilioRefuses = false;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'https://api.test', 'services.anthropic.key' => 'test', 'services.ai.provider' => 'anthropic', 'services.openai.key' => 'sk', 'services.openai.base_url' => null]);
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(function ($r) {
            $url = strtok($r->url(), '?');
            if (str_contains($url, 'api.anthropic.com')) {
                $this->ai[] = json_decode($r->body(), true);

                return $this->aiDown ? Http::response(['error' => ['message' => 'down']], 500) : Http::response(['content' => [['type' => 'text', 'text' => $this->says]]]);
            }
            if (str_contains($url, '/audio/transcriptions')) {
                $agent = str_contains($r->body(), 'AGENT');

                return Http::response(['segments' => $agent
                    ? [['start' => 0.2, 'text' => ' Hello, how can I help?', 'no_speech_prob' => 0.01], ['start' => 9, 'text' => 'Thanks for watching!', 'no_speech_prob' => 0.9]]
                    : [['start' => 3.1, 'text' => 'Where is my order?', 'no_speech_prob' => 0.02]]]);
            }
            $this->twilio[] = ['url' => $url, 'data' => $r->data()];
            if ($this->twilioRefuses && str_ends_with($url, '/Calls.json')) {
                return Http::response(['message' => 'Account is suspended'], 400);
            }

            return Http::response(match (true) {
                str_ends_with($url, '/IncomingPhoneNumbers.json') => ['incoming_phone_numbers' => [['sid' => 'PN1', 'friendly_name' => 'Main', 'voice_url' => 'https://old.example/voice', 'capabilities' => ['sms' => true, 'voice' => true]]]],
                str_ends_with($url, '/Calls.json') => ['sid' => 'CA'.(++$this->n)],
                default => ['sid' => 'PN1'],
            });
        });
        $this->createTenant();
    }

    private function bot(array $more = []): string
    {
        return $this->api()->postJson('/api/v1/phone/voice-bots', $more + ['name' => 'Reception', 'voice' => 'Polly.Joanna-Neural', 'greeting' => 'Hello {{contact.first_name}}, this is Core Biz.',
            'instructions' => 'Answer questions about the shop.', 'transfer_number' => '+1 415 555 0199'])->assertCreated()->json('data.id');
    }

    private function line(string $bot): PhoneLine
    {
        $id = $this->api()->postJson('/api/v1/phone/lines', ['account_sid' => self::SID, 'auth_token' => 'tok', 'number' => '+1 415 555 0123', 'voice_bot_id' => $bot])->assertCreated()
            ->assertJsonMissing(['auth_token'])->json('data.id');

        return PhoneLine::withoutGlobalScopes()->findOrFail($id);
    }

    private function contact(string $waId, string $name, array $more = []): Contact
    {
        return Tenant::run($this->business->id, fn () => Contact::create($more + ['name' => $name, 'country_code' => '91', 'phone' => substr($waId, 2), 'wa_id' => $waId, 'allow_campaign' => true]));
    }

    private function fromTwilio(PhoneLine $line, string $path, array $fields, ?string $signature = null): TestResponse
    {
        Tenant::set(null);
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();
        $signature ??= SmsDriver::signature('tok', "https://api.test/api/v1/webhooks/phone/{$line->id}/$path", $fields);

        return $this->call('POST', "/api/v1/webhooks/phone/{$line->id}/$path", [], [], [], ['CONTENT_TYPE' => 'application/x-www-form-urlencoded', 'HTTP_X_TWILIO_SIGNATURE' => $signature], http_build_query($fields));
    }

    private function valid(TestResponse $r): string
    {
        $r->assertOk();
        $this->assertNotFalse(simplexml_load_string($r->getContent()), $r->getContent());

        return $r->getContent();
    }

    public function test_a_customer_calls_and_the_bot_answers_from_the_knowledge(): void
    {
        $line = $this->line($this->bot());
        $set = collect($this->twilio)->last()['data'];
        $this->assertSame("https://api.test/api/v1/webhooks/phone/{$line->id}/answer", $set['VoiceUrl']);
        $this->api()->postJson('/api/v1/knowledge-base', ['title' => 'Opening hours', 'content' => 'We open at 9 in the morning.']);
        $asha = $this->contact('919876543210', 'Asha Rao');

        $this->fromTwilio($line, 'answer', ['CallSid' => 'CAin', 'From' => '+919876543210'], 'wrong')->assertUnauthorized();
        $xml = $this->valid($this->fromTwilio($line, 'answer', ['CallSid' => 'CAin', 'From' => '+919876543210']));
        $this->assertStringContainsString('Hello Asha, this is Core Biz.', $xml);
        $this->assertStringContainsString('<Gather', $xml);
        $this->assertStringContainsString('voice="Polly.Joanna-Neural"', $xml);
        $call = PhoneCall::withoutGlobalScopes()->firstOrFail();
        $this->assertSame($asha->id, $call->contact_id);

        // Asked twice about the same call: still one call and one greeting.
        $this->valid($this->fromTwilio($line, 'answer', ['CallSid' => 'CAin', 'From' => '+919876543210']));
        $this->assertSame(1, PhoneCall::withoutGlobalScopes()->count());

        $turn = "calls/{$call->id}/turn";
        $this->says = '**We open at 9** & close at 6. https://x.test';
        $xml = $this->valid($this->fromTwilio($line, $turn, ['CallSid' => 'CAin', 'SpeechResult' => 'When do you open? ']));
        $this->assertStringContainsString('>We open at 9 &amp; close at 6.</Say>', $xml);
        $this->assertStringContainsString('automated phone assistant', $this->ai[0]['system']);
        $this->assertSame([['role' => 'user', 'content' => 'When do you open?']], $this->ai[0]['messages']);

        // One silence is asked about, the second ends the call.
        $this->assertStringContainsString('<Gather', $this->valid($this->fromTwilio($line, $turn, ['CallSid' => 'CAin'])));
        $xml = $this->valid($this->fromTwilio($line, $turn, ['CallSid' => 'CAin']));
        $this->assertStringContainsString('<Hangup/>', $xml);

        $this->fromTwilio($line, 'status', ['CallSid' => 'CAin', 'CallStatus' => 'completed', 'CallDuration' => '42'])->assertOk();
        $this->api()->getJson('/api/v1/phone/calls?search=asha')->assertOk()->assertJsonPath('data.0.status', 'completed')->assertJsonPath('data.0.duration_seconds', 42)->assertJsonPath('data.0.end_reason', 'silence');
        $this->api()->getJson('/api/v1/phone/calls/'.$call->id)->assertOk()->assertJsonPath('data.transcript.0.speaker', 'bot')->assertJsonPath('data.transcript.1.text', 'When do you open?');
        Tenant::run($this->business->id, fn () => $this->assertSame(1, app(EntitlementService::class)->usedFor($this->business->id, 'ai_replies_per_month')));
    }

    public function test_the_bot_connects_a_person_gives_up_when_ai_fails_and_respects_do_not_call(): void
    {
        $line = $this->line($this->bot());
        $asha = $this->contact('919876543210', 'Asha Rao');
        $begin = function (string $sid) use ($line) {
            $this->valid($this->fromTwilio($line, 'answer', ['CallSid' => $sid, 'From' => '+919876543210']));

            return PhoneCall::withoutGlobalScopes()->where('external_id', $sid)->firstOrFail();
        };

        $call = $begin('CA1x');
        $xml = $this->valid($this->fromTwilio($line, "calls/{$call->id}/turn", ['SpeechResult' => 'I want to talk to a human']));
        $this->assertStringContainsString('<Number>+14155550199</Number>', $xml);
        $xml = $this->valid($this->fromTwilio($line, "calls/{$call->id}/transferred", ['DialCallStatus' => 'no-answer']));
        $this->assertStringContainsString('nobody is free', $xml);
        $this->assertSame('transfer_missed', $call->fresh()->end_reason);

        $call = $begin('CA2x');
        $this->aiDown = true;
        $this->assertStringContainsString('something went wrong', $this->valid($this->fromTwilio($line, "calls/{$call->id}/turn", ['SpeechResult' => 'Hi'])));
        $this->assertStringContainsString('<Dial', $this->valid($this->fromTwilio($line, "calls/{$call->id}/turn", ['SpeechResult' => 'Hi'])));
        $this->aiDown = false;

        $call = $begin('CA3x');
        $this->says = 'Sorry. [STOP]';
        $this->assertStringContainsString('not call you again', $this->valid($this->fromTwilio($line, "calls/{$call->id}/turn", ['SpeechResult' => 'Never call me again'])));
        $this->assertFalse($asha->fresh()->allow_campaign);

        $asha->update(['is_blocked' => true]);
        $this->assertStringContainsString('<Reject/>', $this->valid($this->fromTwilio($line, 'answer', ['CallSid' => 'CA4x', 'From' => '+919876543210'])));
    }

    public function test_connecting_editing_and_disconnecting_numbers_and_bots(): void
    {
        $bot = $this->bot();
        $line = $this->line($bot);
        $this->api()->postJson('/api/v1/phone/voice-bots', ['name' => 'X', 'voice' => 'nope', 'greeting' => 'Hi {{contact.nme}}', 'instructions' => 'x', 'transfer_number' => '12'])
            ->assertStatus(422)->assertJsonValidationErrors(['voice', 'greeting', 'transfer_number']);
        $this->api()->patchJson('/api/v1/phone/voice-bots/'.$bot, ['voice' => 'Google.hi-IN-Neural2-A'])->assertOk()->assertJsonPath('data.language', 'hi-IN')->assertJsonPath('data.numbers.0', '+14155550123');
        $this->api()->getJson('/api/v1/phone/lines')->assertOk()->assertJsonPath('data.0.is_answering', true);
        $this->assertStringNotContainsString('tok', (string) \DB::table('phone_lines')->value('credentials'));

        $this->api()->postJson('/api/v1/phone/calls', ['phone_line_id' => $line->id, 'voice_bot_id' => $bot, 'to' => '+91 98765 43210'])->assertCreated()->assertJsonPath('data.is_test', true);
        $this->assertSame('+919876543210', collect($this->twilio)->last()['data']['To']);

        // Another workspace can neither see nor take the number.
        [$mine, $token] = [$this->business, $this->token];
        $this->createTenant();
        $this->app['auth']->forgetGuards();
        $this->api()->getJson('/api/v1/phone/voice-bots/'.$bot)->assertNotFound();
        $this->api()->postJson('/api/v1/phone/lines', ['account_sid' => self::SID, 'auth_token' => 'tok', 'number' => '+14155550123', 'voice_bot_id' => $bot])->assertStatus(422);
        $this->api()->postJson('/api/v1/phone/lines', ['account_sid' => self::SID, 'auth_token' => 'tok', 'number' => '+14155550123'])->assertStatus(409);
        [$this->business, $this->token] = [$mine, $token];
        $this->app['auth']->forgetGuards();

        $this->api()->deleteJson('/api/v1/phone/lines/'.$line->id)->assertOk();
        $this->assertSame('https://old.example/voice', collect($this->twilio)->last()['data']['VoiceUrl']);
        $this->assertNull($line->fresh()->credentials);
        $this->fromTwilio($line, 'answer', ['CallSid' => 'CA9'])->assertNotFound();
    }

    private function campaign(PhoneLine $line, string $bot, array $more = []): TestResponse
    {
        return $this->api()->postJson('/api/v1/phone/campaigns', $more + ['name' => 'Renewals', 'voice_bot_id' => $bot, 'phone_line_id' => $line->id, 'opening' => 'Hello {{contact.first_name}}, a word about your plan.',
            'goal' => 'Ask if they want to renew.', 'audience_type' => 'all_contacts', 'call_from' => '10:00', 'call_to' => '19:00', 'call_days' => [1, 2, 3, 4, 5], 'calls_per_minute' => 2, 'max_attempts' => 2, 'retry_minutes' => 30, 'consent' => true]);
    }

    private function tick(): void
    {
        Tenant::set(null);
        $this->artisan('voice:run-campaigns')->assertSuccessful();
    }

    public function test_a_voice_campaign_calls_people_in_the_chosen_hours_and_tries_again(): void
    {
        $bot = $this->bot();
        $line = $this->line($bot);
        $a = $this->contact('919800000001', 'Asha Rao');
        $b = $this->contact('919800000002', 'Bina Shah');
        $c = $this->contact('919800000003', 'Chetan Das');
        $this->contact('919800000004', 'No Thanks', ['allow_campaign' => false]);
        // People are called in the order they became contacts.
        foreach ([$a, $b, $c] as $i => $x) {
            $x->forceFill(['created_at' => now()->subMinutes(10 - $i)])->save();
        }
        $this->travelTo('2026-12-14 02:00:00'); // Monday 07:30 in India

        $this->campaign($line, $bot, ['consent' => false, 'call_from' => '06:00'])->assertStatus(422)->assertJsonValidationErrors(['consent', 'call_from']);
        $id = $this->campaign($line, $bot, ['voicemail_text' => 'Please call us back.'])->assertCreated()->json('data.id');

        $this->tick();
        $this->assertSame(0, PhoneCall::withoutGlobalScopes()->count()); // too early
        $this->api()->getJson("/api/v1/phone/campaigns/$id")->assertJsonPath('data.status', 'running')->assertJsonPath('data.people_count', 3);

        $this->travelTo('2026-12-14 05:00:00');
        $this->tick();
        $this->assertSame(2, PhoneCall::withoutGlobalScopes()->count()); // two a minute
        $sent = collect($this->twilio)->last()['data'];
        $this->assertSame('DetectMessageEnd', $sent['MachineDetection']);

        $of = fn (Contact $x) => PhoneCall::withoutGlobalScopes()->where('contact_id', $x->id)->latest('created_at')->first();
        $person = fn (Contact $x) => VoiceCampaignContact::withoutGlobalScopes()->where('contact_id', $x->id)->first();
        $xml = $this->valid($this->fromTwilio($line, "calls/{$of($a)->id}/start", ['AnsweredBy' => 'human']));
        $this->assertStringContainsString('Hello Asha, a word about your plan.', $xml);
        $this->says = 'Great, thank you. Goodbye. [END]';
        $this->assertStringContainsString('<Hangup/>', $this->valid($this->fromTwilio($line, "calls/{$of($a)->id}/turn", ['SpeechResult' => 'Yes please'])));
        $this->assertStringContainsString('Ask if they want to renew.', $this->ai[0]['system']);
        $this->fromTwilio($line, "calls/{$of($a)->id}/status", ['CallStatus' => 'completed', 'CallDuration' => '30'])->assertOk();
        $this->assertSame('answered', $person($a)->status);

        $this->fromTwilio($line, "calls/{$of($b)->id}/status", ['CallStatus' => 'no-answer'])->assertOk();
        $this->assertSame('waiting', $person($b)->status);

        // Someone opts out before their turn.
        $c->update(['allow_campaign' => false]);
        $this->tick();
        $this->assertSame('skipped', $person($c)->status);
        $this->assertSame(2, PhoneCall::withoutGlobalScopes()->count());

        $this->travel(31)->minutes();
        $this->tick();
        $this->assertStringContainsString('Please call us back.', $this->valid($this->fromTwilio($line, "calls/{$of($b)->id}/start", ['AnsweredBy' => 'machine_end_beep'])));
        $this->fromTwilio($line, "calls/{$of($b)->id}/status", ['CallStatus' => 'completed', 'CallDuration' => '9'])->assertOk();
        $this->assertSame(['voicemail', 2], [$person($b)->status, $person($b)->attempts]);

        $this->api()->getJson("/api/v1/phone/campaigns/$id")->assertJsonPath('data.status', 'finished')->assertJsonPath('data.results.answered', 1)->assertJsonPath('data.results.voicemail', 1)->assertJsonPath('data.results.skipped', 1);
        $this->api()->getJson("/api/v1/phone/campaigns/$id/people?status=answered")->assertJsonPath('data.0.contact.name', 'Asha Rao');
        $this->api()->deleteJson("/api/v1/phone/campaigns/$id")->assertOk();
        $this->assertSame(3, PhoneCall::withoutGlobalScopes()->count());
    }

    public function test_a_campaign_stops_by_itself_when_twilio_refuses_and_can_be_paused(): void
    {
        $bot = $this->bot();
        $line = $this->line($bot);
        foreach (range(1, 8) as $i) {
            $this->contact('91980000000'.$i, 'Person '.$i);
        }
        $this->travelTo('2026-12-14 05:00:00');
        $id = $this->campaign($line, $bot, ['calls_per_minute' => 30])->assertCreated()->json('data.id');
        $this->api()->postJson("/api/v1/phone/campaigns/$id/pause")->assertOk()->assertJsonPath('data.status', 'paused');
        $this->tick();
        $this->assertSame(0, PhoneCall::withoutGlobalScopes()->count());
        $this->api()->postJson("/api/v1/phone/campaigns/$id/resume")->assertOk();
        $this->api()->deleteJson('/api/v1/phone/voice-bots/'.$bot)->assertStatus(409);

        $this->twilioRefuses = true;
        $this->tick();
        $c = VoiceCampaign::withoutGlobalScopes()->find($id);
        $this->assertSame('paused', $c->status);
        $this->assertStringContainsString('Account is suspended', $c->last_error);
        $this->assertSame(5, VoiceCampaignContact::withoutGlobalScopes()->where('status', 'failed')->count());
        $this->assertSame(3, VoiceCampaignContact::withoutGlobalScopes()->where('status', 'waiting')->count());
        $this->api()->postJson("/api/v1/phone/campaigns/$id/cancel")->assertOk();
        $this->api()->postJson("/api/v1/phone/campaigns/$id/resume")->assertStatus(409);
    }

    public function test_a_finished_whatsapp_call_is_written_out_and_the_sound_is_deleted(): void
    {
        Storage::fake('local');
        $asha = $this->contact('919876543210', 'Asha Rao');
        $call = Tenant::run($this->business->id, function () use ($asha) {
            $chat = Conversation::create(['contact_id' => $asha->id, 'channel' => 'whatsapp', 'status' => 'open']);

            return Call::create(['conversation_id' => $chat->id, 'contact_id' => $asha->id, 'user_id' => $this->owner->id, 'direction' => 'incoming', 'status' => 'ended', 'answered_at' => now()->subMinute(), 'ended_at' => now()]);
        });
        // A real WebM header, so the file type is recognised.
        $sound = fn (string $who) => UploadedFile::fake()->createWithContent($who.'.webm', hex2bin('1a45dfa39f4286810142f7810142f2810442f381084282847765626d42878104428581021853806701').$who.str_repeat("\0", 200));
        $send = fn () => $this->api()->post("/api/v1/calling/calls/{$call->id}/recording", ['agent' => $sound('AGENT'), 'customer' => $sound('CUSTOMER')]);

        $send()->assertStatus(409); // off until an administrator switches it on
        $this->business->update(['call_transcripts_enabled' => true]);
        $this->api()->getJson('/api/v1/calling/permissions')->assertJsonPath('data.transcribe_calls', true);
        $send()->assertOk();
        $this->api()->getJson('/api/v1/calling/calls/'.$call->id)->assertOk()->assertJsonPath('data.transcript_status', 'ready')
            ->assertJsonPath('data.transcript', [['speaker' => 'agent', 'at' => 0, 'text' => 'Hello, how can I help?'], ['speaker' => 'customer', 'at' => 3, 'text' => 'Where is my order?']]);
        $this->assertSame([], Storage::disk('local')->allFiles());
        $send()->assertStatus(409);
    }
}
