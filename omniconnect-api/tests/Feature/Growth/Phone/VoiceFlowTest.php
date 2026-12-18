<?php

namespace Tests\Feature\Growth\Phone;

use App\Models\BusinessHours;
use App\Models\BusinessUser;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\PhoneCall;
use App\Models\PhoneLine;
use App\Models\User;
use App\Services\Bot\BotEngine;
use App\Services\Channels\SmsDriver;
use App\Support\Tenant;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Core\CoreTestCase;

/** Voice flows: phone lines answered step by step (say, play, keypad menus, transfers, voicemail…). */
class VoiceFlowTest extends CoreTestCase
{
    private const SID = 'ACaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private const CALLER = '+919876543210';

    /** @var list<array{method: string, url: string}> */
    private array $twilio = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'https://api.test']);
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(function ($r) {
            $url = strtok($r->url(), '?');
            $this->twilio[] = ['method' => $r->method(), 'url' => $url];

            return match (true) {
                str_ends_with($url, '/IncomingPhoneNumbers.json') => Http::response(['incoming_phone_numbers' => [['sid' => 'PN1', 'friendly_name' => 'Main', 'voice_url' => '', 'capabilities' => ['voice' => true]]]]),
                str_ends_with($url, '.mp3') => Http::response('ID3-voicemail', 200, ['Content-Type' => 'audio/mpeg']),
                default => Http::response(['sid' => 'X']),
            };
        });
        $this->createTenant();
    }

    // ---- helpers -------------------------------------------------------------------------

    private function bot(): string
    {
        return $this->api()->postJson('/api/v1/phone/voice-bots', ['name' => 'Reception', 'voice' => 'Polly.Joanna-Neural', 'greeting' => 'Hello, this is the assistant.',
            'instructions' => 'Answer questions.'])->assertCreated()->json('data.id');
    }

    private function line(?string $bot = null, string $number = '+1 415 555 0123'): PhoneLine
    {
        $id = $this->api()->postJson('/api/v1/phone/lines', array_filter(['account_sid' => self::SID, 'auth_token' => 'tok', 'number' => $number, 'voice_bot_id' => $bot]))
            ->assertCreated()->json('data.id');

        return PhoneLine::withoutGlobalScopes()->findOrFail($id);
    }

    private function flow(string $name = 'Main menu'): string
    {
        return $this->api()->postJson('/api/v1/bot/flows', ['name' => $name, 'trigger_type' => 'phone_call', 'voice' => 'Polly.Amy-Neural'])
            ->assertCreated()->assertJsonPath('data.trigger_type', 'phone_call')->assertJsonPath('data.voice', 'Polly.Amy-Neural')->json('data.id');
    }

    private function node(string $id, string $type, array $more = [], bool $start = false): array
    {
        return ['client_id' => $id, 'node_type' => $type, 'position_x' => 0, 'position_y' => 0, 'is_start_node' => $start] + $more;
    }

    private function edge(string $from, string $to, ?string $branch = null): array
    {
        return ['source_node_id' => $from, 'target_node_id' => $to, 'condition_value' => $branch];
    }

    /** Hours → menu (1 transfer, 2 digits → say → voice bot; no key → voicemail → goodbye). Closed → hang up. */
    private function graph(string $bot): array
    {
        return [
            'nodes' => [
                $this->node('hours', 'voice_hours', [], true),
                $this->node('closed', 'voice_hangup', ['content_text' => 'We are closed. Goodbye.']),
                $this->node('menu', 'voice_menu', ['content_text' => 'Press 1 for sales or 2 for your order.', 'voice_settings' => [
                    'options' => [['key' => '1', 'label' => 'Sales'], ['key' => '2', 'label' => 'Orders']], 'retries' => 1, 'timeout' => 5]]),
                $this->node('transfer', 'voice_transfer', ['voice_settings' => ['number' => '+1 415 555 0199', 'caller_id' => 'caller', 'dial_timeout' => 20]]),
                $this->node('digits', 'voice_digits', ['content_text' => 'Type your order number, then hash.', 'save_variable' => 'order', 'voice_settings' => ['max_digits' => 6]]),
                $this->node('say', 'voice_say', ['content_text' => 'You typed {{order}}.', 'voice_settings' => ['voice' => 'Polly.Brian-Neural']]),
                $this->node('handover', 'voice_bot', ['voice_settings' => ['voice_bot_id' => $bot]]),
                $this->node('vm', 'voice_record', ['content_text' => 'Leave a message after the tone.', 'voice_settings' => ['max_length' => 60]]),
                $this->node('bye', 'voice_hangup', ['content_text' => 'Thanks, we will call you back.']),
            ],
            'edges' => [
                $this->edge('hours', 'menu', 'open'), $this->edge('hours', 'closed', 'closed'),
                $this->edge('menu', 'transfer', '1'), $this->edge('menu', 'digits', '2'), $this->edge('menu', 'vm', 'timeout'),
                $this->edge('transfer', 'vm', 'no_answer'),
                $this->edge('digits', 'say'), $this->edge('say', 'handover'),
                $this->edge('vm', 'bye'),
            ],
        ];
    }

    /** A live voice flow answering a new line. */
    private function liveFlow(): array
    {
        $bot = $this->bot();
        $line = $this->line();
        $flow = $this->flow();
        $this->api()->postJson("/api/v1/bot/flows/{$flow}/publish", $this->graph($bot))->assertOk()->assertJsonPath('data.is_active', true);
        $this->api()->putJson("/api/v1/bot/flows/{$flow}/phone-lines", ['phone_line_ids' => [$line->id]])->assertOk()
            ->assertJsonPath('data.phone_lines.0.id', $line->id);

        return [$line->fresh(), $flow, $bot];
    }

    private function fromTwilio(PhoneLine $line, string $path, array $fields, ?string $signature = null): TestResponse
    {
        Tenant::set(null);
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();
        $signature ??= SmsDriver::signature('tok', "https://api.test/api/v1/webhooks/phone/{$line->id}/$path", $fields);

        return $this->call('POST', "/api/v1/webhooks/phone/{$line->id}/$path", [], [], [], ['CONTENT_TYPE' => 'application/x-www-form-urlencoded', 'HTTP_X_TWILIO_SIGNATURE' => $signature], http_build_query($fields));
    }

    private function xml(TestResponse $res): \SimpleXMLElement
    {
        $res->assertOk();
        $xml = simplexml_load_string($res->getContent());
        $this->assertNotFalse($xml, 'TwiML is not valid XML: '.$res->getContent());

        return $xml;
    }

    private function answer(PhoneLine $line, string $sid = 'CA1'): array
    {
        $xml = $this->xml($this->fromTwilio($line, 'answer', ['CallSid' => $sid, 'From' => self::CALLER]));

        return [$xml, PhoneCall::withoutGlobalScopes()->where('external_id', $sid)->firstOrFail()];
    }

    private function step(PhoneLine $line, PhoneCall $call, array $fields = []): \SimpleXMLElement
    {
        return $this->xml($this->fromTwilio($line, "calls/{$call->id}/flow", ['CallSid' => $call->external_id] + $fields));
    }

    private function flowUrl(PhoneLine $line, PhoneCall $call): string
    {
        return "https://api.test/api/v1/webhooks/phone/{$line->id}/calls/{$call->id}/flow";
    }

    private function as(string $token): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json']);
    }

    // ---- tests ---------------------------------------------------------------------------

    public function test_the_menu_asks_again_then_gives_up_on_a_wrong_key(): void
    {
        [$line, $flow] = $this->liveFlow();
        [$xml, $call] = $this->answer($line);
        $this->assertSame($flow, $call->bot_flow_id);
        $this->assertNull($call->voice_bot_id);

        $gather = $xml->Gather;
        $this->assertSame(['dtmf', '1', '', '5', 'true', $this->flowUrl($line, $call)],
            [(string) $gather['input'], (string) $gather['numDigits'], (string) $gather['finishOnKey'], (string) $gather['timeout'], (string) $gather['actionOnEmptyResult'], (string) $gather['action']]);
        $this->assertSame('Press 1 for sales or 2 for your order.', (string) $gather->Say);
        $this->assertSame(['Polly.Amy-Neural', 'en-GB'], [(string) $gather->Say['voice'], (string) $gather->Say['language']]);

        // A key that is no option: told so and asked again (retries: 1).
        $xml = $this->step($line, $call, ['Digits' => '9']);
        $this->assertSame('Sorry, that is not one of the options.', (string) $xml->Say);
        $this->assertSame('Press 1 for sales or 2 for your order.', (string) $xml->Gather->Say);

        // Again a wrong key, no "invalid" path: an apology and the call ends.
        $xml = $this->step($line, $call, ['Digits' => '7']);
        $this->assertSame('Thank you for your time. Goodbye.', (string) $xml->Say);
        $this->assertCount(1, $xml->Hangup);
        $this->assertSame('goodbye', $call->fresh()->end_reason);

        // Twilio's late request after the end changes nothing.
        $this->assertCount(1, $this->step($line, $call, ['Digits' => '1'])->Hangup);
    }

    public function test_no_key_takes_the_timeout_path_to_voicemail_and_the_call_shows_its_path(): void
    {
        [$line] = $this->liveFlow();
        [, $call] = $this->answer($line);

        $xml = $this->step($line, $call);
        $this->assertSame('Sorry, I did not get that.', (string) $xml->Say);
        $this->assertCount(1, $xml->Gather);

        $xml = $this->step($line, $call);
        $this->assertSame('Leave a message after the tone.', (string) $xml->Say);
        $record = $xml->Record;
        $this->assertSame(['60', 'true', $this->flowUrl($line, $call), "https://api.test/api/v1/webhooks/phone/{$line->id}/calls/{$call->id}/voicemail"],
            [(string) $record['maxLength'], (string) $record['playBeep'], (string) $record['action'], (string) $record['recordingStatusCallback']]);

        $this->fromTwilio($line, "calls/{$call->id}/voicemail", ['CallSid' => $call->external_id, 'RecordingSid' => 'REvm', 'RecordingStatus' => 'completed', 'RecordingDuration' => '12'], 'forged')->assertUnauthorized();
        $this->fromTwilio($line, "calls/{$call->id}/voicemail", ['CallSid' => $call->external_id, 'RecordingSid' => 'REvm', 'RecordingStatus' => 'completed', 'RecordingDuration' => '12'])->assertOk();
        $xml = $this->step($line, $call, ['RecordingDuration' => '12', 'RecordingUrl' => 'https://api.twilio.com/x']);
        $this->assertSame('Thanks, we will call you back.', (string) $xml->Say);
        $this->assertCount(1, $xml->Hangup);

        $show = $this->api()->getJson("/api/v1/phone/calls/{$call->id}")->assertOk()
            ->assertJsonPath('data.flow.name', 'Main menu')
            ->assertJsonPath('data.voicemail', ['status' => 'completed', 'seconds' => 12]);
        $types = array_column($show->json('data.path'), 'type');
        $this->assertSame(['voice_hours', 'voice_menu', 'voice_menu', 'voice_record', 'voice_hangup'], $types);
        $this->assertSame('open', $show->json('data.path.0.result'));
        $this->assertStringNotContainsString('REvm', $show->getContent());

        $res = $this->api()->get("/api/v1/phone/calls/{$call->id}/voicemail")->assertOk();
        $this->assertSame('ID3-voicemail', $res->streamedContent());
        $this->assertSame('https://api.twilio.com/2010-04-01/Accounts/'.self::SID.'/Recordings/REvm.mp3', collect($this->twilio)->last()['url']);
        $this->api()->deleteJson("/api/v1/phone/calls/{$call->id}/voicemail")->assertOk();
        $this->assertSame('deleted', $call->fresh()->voicemail_status);
    }

    public function test_transfer_uses_the_callers_number_and_falls_back_when_nobody_answers(): void
    {
        [$line] = $this->liveFlow();
        [, $call] = $this->answer($line);

        $xml = $this->step($line, $call, ['Digits' => '1']);
        $dial = $xml->Dial;
        $this->assertSame(['20', self::CALLER, $this->flowUrl($line, $call), '+14155550199'],
            [(string) $dial['timeout'], (string) $dial['callerId'], (string) $dial['action'], (string) $dial->Number]);

        // Nobody picked up: the "no answer" path (voicemail).
        $xml = $this->step($line, $call, ['DialCallStatus' => 'no-answer']);
        $this->assertCount(1, $xml->Record);
        $this->assertNull($call->fresh()->end_reason);

        // On another call the colleague answers: when they hang up, so do we.
        [, $other] = $this->answer($line, 'CA2');
        $this->step($line, $other, ['Digits' => '1']);
        $this->assertCount(1, $this->step($line, $other, ['DialCallStatus' => 'completed'])->Hangup);
        $this->assertSame('transferred', $other->fresh()->end_reason);
        $this->assertSame('1', $this->api()->getJson("/api/v1/phone/calls/{$other->id}")->json('data.digits'));
    }

    public function test_collected_digits_are_spoken_back_and_the_voice_bot_takes_over(): void
    {
        [$line, , $bot] = $this->liveFlow();
        [, $call] = $this->answer($line);

        $gather = $this->step($line, $call, ['Digits' => '2'])->Gather;
        $this->assertSame(['dtmf', '6', '#'], [(string) $gather['input'], (string) $gather['numDigits'], (string) $gather['finishOnKey']]);

        $xml = $this->step($line, $call, ['Digits' => '1234']);
        $this->assertSame('You typed 1234.', (string) $xml->Say);
        $this->assertSame('Polly.Brian-Neural', (string) $xml->Say['voice']);
        // The voice bot greets and listens on its own webhook.
        $this->assertSame('dtmf speech', (string) $xml->Gather['input']);
        $this->assertSame("https://api.test/api/v1/webhooks/phone/{$line->id}/calls/{$call->id}/turn", (string) $xml->Gather['action']);
        $this->assertSame('Hello, this is the assistant.', (string) $xml->Gather->Say);

        $call->refresh();
        $this->assertSame($bot, $call->voice_bot_id);
        $this->assertSame('1234', $call->flow_state['vars']['order']);
        $this->assertSame('21234', $call->flow_state['digits']);
    }

    public function test_outside_business_hours_the_closed_path_runs(): void
    {
        [$line] = $this->liveFlow();
        Tenant::run($this->business->id, fn () => BusinessHours::create(['working_hours_config' => ['enabled' => true, 'timezone' => 'UTC',
            'days' => array_map(fn ($d) => ['day' => $d, 'enabled' => false, 'start' => '09:00', 'end' => '18:00'], ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'])]]));

        [$xml, $call] = $this->answer($line);
        $this->assertSame('We are closed. Goodbye.', (string) $xml->Say);
        $this->assertCount(1, $xml->Hangup);
        $this->assertSame('closed', $call->fresh()->flow_state['history'][0]['result']);
    }

    public function test_a_flow_going_round_in_circles_is_stopped(): void
    {
        $line = $this->line();
        $flow = $this->flow('Loop');
        $this->api()->postJson("/api/v1/bot/flows/{$flow}/publish", ['nodes' => [
            $this->node('a', 'voice_say', ['content_text' => 'One'], true), $this->node('b', 'voice_say', ['content_text' => 'Two']),
        ], 'edges' => [$this->edge('a', 'b'), $this->edge('b', 'a')]])->assertOk();
        $this->api()->patchJson("/api/v1/phone/lines/{$line->id}", ['bot_flow_id' => $flow])->assertOk()->assertJsonPath('data.bot_flow_id', $flow)
            ->assertJsonPath('data.is_answering', true);

        [$xml, $call] = $this->answer($line);
        $this->assertLessThanOrEqual(42, count($xml->Say));
        $this->assertSame('Sorry, I can not help you right now. Please call again later. Goodbye.', (string) $xml->Say[count($xml->Say) - 1]);
        $this->assertCount(1, $xml->Hangup);
        $this->assertSame('flow_loop', $call->fresh()->end_reason);
    }

    public function test_signatures_are_checked_and_audio_is_served_only_on_a_signed_address(): void
    {
        Storage::fake('public');
        $line = $this->line();
        $flow = $this->flow('Music');
        $media = $this->api()->post("/api/v1/bot/flows/{$flow}/upload-media", ['file' => UploadedFile::fake()->create('welcome.mp3', 20, 'audio/mpeg')])
            ->assertCreated()->assertJsonPath('data.media_type', 'audio')->json('data');
        $this->api()->postJson("/api/v1/bot/flows/{$flow}/publish", ['nodes' => [
            $this->node('p', 'voice_play', ['media_items' => [['bot_media_id' => $media['id'], 'sys_filename' => $media['sys_filename'], 'filename' => 'welcome.mp3', 'media_type' => 'audio']]], true),
        ], 'edges' => []])->assertOk();
        $this->api()->putJson("/api/v1/bot/flows/{$flow}/phone-lines", ['phone_line_ids' => [$line->id]])->assertOk();

        $this->fromTwilio($line, 'answer', ['CallSid' => 'CAx', 'From' => self::CALLER], 'forged')->assertUnauthorized();
        $this->assertSame(0, PhoneCall::withoutGlobalScopes()->count());

        [$xml, $call] = $this->answer($line);
        $this->fromTwilio($line, "calls/{$call->id}/flow", ['CallSid' => 'CA1', 'Digits' => '1'], 'forged')->assertUnauthorized();
        $url = (string) $xml->Play;
        $this->assertStringStartsWith("https://api.test/api/v1/webhooks/phone/{$line->id}/audio/{$media['id']}?expires=", $url);
        $this->assertCount(1, $xml->Hangup);

        $path = substr($url, strlen('https://api.test'));
        $this->get($path)->assertOk();
        $this->get(str_replace('signature=', 'signature=0', $path))->assertNotFound();
        $this->get("/api/v1/webhooks/phone/{$line->id}/audio/{$media['id']}")->assertNotFound();
    }

    public function test_lines_without_a_flow_answer_as_before_and_a_switched_off_flow_does_not_answer(): void
    {
        $bot = $this->bot();
        $line = $this->line($bot);
        [$xml, $call] = $this->answer($line);
        $this->assertSame('dtmf speech', (string) $xml->Gather['input']);
        $this->assertSame($bot, $call->voice_bot_id);
        $this->assertNull($call->bot_flow_id);
        $this->assertNull($call->flow_state);

        // Linked to a flow that is not live: the caller hears that nobody can take the call.
        $flow = $this->flow('Draft flow');
        $this->api()->patchJson("/api/v1/phone/lines/{$line->id}", ['bot_flow_id' => $flow])->assertOk()
            ->assertJsonPath('data.voice_bot_id', null)->assertJsonPath('data.is_answering', false)->assertJsonPath('data.bot_flow_name', 'Draft flow');
        [$xml] = $this->answer($line->fresh(), 'CA2');
        $this->assertSame('Sorry, we can not take your call right now. Please call again later. Goodbye.', (string) $xml->Say);

        // Picking a voice bot again takes the line off the flow.
        $this->api()->patchJson("/api/v1/phone/lines/{$line->id}", ['voice_bot_id' => $bot])->assertOk()->assertJsonPath('data.bot_flow_id', null);
        $this->api()->putJson("/api/v1/bot/flows/{$flow}/phone-lines", ['phone_line_ids' => [$line->id]])->assertOk();
        $this->api()->putJson("/api/v1/bot/flows/{$flow}/phone-lines", ['phone_line_ids' => []])->assertOk()->assertJsonPath('data.phone_lines', []);
        $this->assertNull($line->fresh()->bot_flow_id);
    }

    public function test_publishing_checks_the_voice_steps_and_flow_kinds_stay_apart(): void
    {
        $bot = $this->bot();
        $flow = $this->flow();
        $graph = $this->graph($bot);
        array_pop($graph['edges']); // vm → bye stays fine; drop an option's path instead:
        $graph['edges'] = array_values(array_filter($graph['edges'], fn ($e) => ! ($e['source_node_id'] === 'menu' && $e['condition_value'] === '2')));
        $graph['nodes'][] = $this->node('t2', 'voice_transfer', ['voice_settings' => ['number' => '12345']]);
        $res = $this->api()->postJson("/api/v1/bot/flows/{$flow}/publish", $graph)->assertStatus(422)->assertJsonPath('data.code', 'CHATBOT_NOT_READY');
        $problems = implode(' ', $res->json('data.problems'));
        $this->assertStringContainsString('Connect option 2 of the "Keypad menu" step.', $problems);
        $this->assertStringContainsString('"Transfer to number" step needs a phone number', $problems);

        // A chat step in a voice flow, and a voice step in a chatbot.
        $this->api()->putJson("/api/v1/bot/flows/{$flow}/save", ['nodes' => [$this->node('m', 'message', ['content_text' => 'Hi'], true)], 'edges' => []])
            ->assertStatus(422)->assertJsonPath('data.code', 'WRONG_FLOW_KIND');
        $chat = $this->api()->postJson('/api/v1/bot/flows', ['name' => 'Chat'])->assertCreated()->json('data.id');
        $this->api()->putJson("/api/v1/bot/flows/{$chat}/save", ['nodes' => [$this->node('s', 'voice_say', ['content_text' => 'Hi'], true)], 'edges' => []])
            ->assertStatus(422)->assertJsonPath('data.nodes', ['voice_say']);
        // Conditions and attributes work in both.
        $this->api()->putJson("/api/v1/bot/flows/{$flow}/save", ['nodes' => [$this->node('c', 'condition', ['conditions' => [['variable' => 'x', 'operator' => 'equals', 'value' => '1']]], true)], 'edges' => []])->assertOk();

        $this->api()->patchJson("/api/v1/bot/flows/{$flow}", ['trigger_type' => 'keyword'])->assertStatus(422);
        $this->api()->patchJson("/api/v1/bot/flows/{$chat}", ['trigger_type' => 'phone_call'])->assertStatus(422);
        $this->api()->putJson("/api/v1/bot/flows/{$chat}/phone-lines", ['phone_line_ids' => []])->assertStatus(422);
    }

    public function test_a_voice_flow_never_runs_on_a_chat(): void
    {
        $flow = $this->flow();
        $conversation = Tenant::run($this->business->id, function () {
            $contact = Contact::create(['name' => 'Asha', 'wa_id' => '919876543210', 'phone' => '9876543210', 'country_code' => '91']);

            return Conversation::create(['contact_id' => $contact->id, 'status' => 'open']);
        });
        $this->api()->postJson("/api/v1/bot/flows/{$flow}/trigger-conversation", ['conversation_id' => $conversation->id])->assertStatus(400);
        $this->assertFalse(app(BotEngine::class)->startSession($conversation, $flow));
    }

    public function test_the_dry_run_reads_out_the_flow_and_takes_keys(): void
    {
        $bot = $this->bot();
        $flow = $this->flow();
        $graph = $this->graph($bot);
        $r = $this->api()->postJson("/api/v1/bot/flows/{$flow}/simulate", $graph)->assertOk()
            ->assertJsonPath('data.status', 'waiting')->assertJsonPath('data.waiting.kind', 'keys')
            ->assertJsonPath('data.waiting.options.0', ['id' => '1', 'label' => '1 · Sales'])
            ->assertJsonPath('data.steps.1.options', ['Press 1: Sales', 'Press 2: Orders']);
        $r = $this->api()->postJson("/api/v1/bot/flows/{$flow}/simulate", $graph + ['outcome' => '2', 'state' => $r->json('data.state')])->assertOk()
            ->assertJsonPath('data.steps.0.text', 'Type your order number, then hash.');
        $this->api()->postJson("/api/v1/bot/flows/{$flow}/simulate", $graph + ['message' => '55#', 'state' => $r->json('data.state')])->assertOk()
            ->assertJsonPath('data.steps.0.text', 'You typed 55#.')
            ->assertJsonPath('data.status', 'handed_off');

        // A key that isn't an option reads the menu again.
        $r = $this->api()->postJson("/api/v1/bot/flows/{$flow}/simulate", $graph)->assertOk();
        $this->api()->postJson("/api/v1/bot/flows/{$flow}/simulate", $graph + ['message' => '8', 'state' => $r->json('data.state')])->assertOk()
            ->assertJsonPath('data.waiting.kind', 'keys');
    }

    public function test_another_workspace_cannot_reach_the_flow_its_lines_or_calls(): void
    {
        [$line, $flow] = $this->liveFlow();
        [, $call] = $this->answer($line);
        [$mine, $token] = [$this->business, $this->token];

        $this->createTenant();
        $theirs = $this->line(null, '+1 415 555 0177');
        $this->as($this->token)->getJson("/api/v1/bot/flows/{$flow}")->assertNotFound();
        $this->as($this->token)->getJson("/api/v1/phone/calls/{$call->id}")->assertNotFound();
        $this->as($this->token)->patchJson("/api/v1/phone/lines/{$theirs->id}", ['bot_flow_id' => $flow])->assertStatus(422);
        $own = $this->flow('Theirs');
        $this->as($this->token)->putJson("/api/v1/bot/flows/{$own}/phone-lines", ['phone_line_ids' => [$line->id]])->assertStatus(422);
        $this->assertSame($flow, $line->fresh()->bot_flow_id);

        // A call on one workspace's line never runs the other's flow.
        [$xml] = $this->answer($theirs, 'CA9');
        $this->assertSame('Sorry, we can not take your call right now. Please call again later. Goodbye.', (string) $xml->Say);
        [$this->business, $this->token] = [$mine, $token];
    }

    public function test_only_administrators_choose_the_lines_of_a_flow(): void
    {
        $line = $this->line();
        $flow = $this->flow();
        $user = User::create(['name' => 'Member', 'email' => uniqid('m').'@example.com', 'password' => 'Password123', 'is_email_verified' => true]);
        BusinessUser::create(['business_id' => $this->business->id, 'user_id' => $user->id, 'roles' => ['automation_manager'], 'accepted_at' => now()]);
        $t = $user->createToken('t');
        $t->accessToken->forceFill(['business_id' => $this->business->id])->save();

        $this->as($t->plainTextToken)->putJson("/api/v1/bot/flows/{$flow}/phone-lines", ['phone_line_ids' => [$line->id]])->assertForbidden();
        $this->assertNull($line->fresh()->bot_flow_id);
    }
}
