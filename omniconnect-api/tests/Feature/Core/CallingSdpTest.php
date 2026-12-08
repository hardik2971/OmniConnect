<?php

namespace Tests\Feature\Core;

use App\Events\Realtime\CallUpdated;
use App\Models\BusinessUser;
use App\Models\Call;
use App\Models\Contact;
use App\Models\Message;
use App\Models\User;
use App\Support\Tenant;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

/** WhatsApp Business Calling: SDP offer/answer relay between Meta (webhook + Graph /calls) and the browser. */
class CallingSdpTest extends CoreTestCase
{
    private const OFFER = "v=0\r\no=- 4611 2 IN IP4 157.240.0.1\r\ns=-\r\nt=0 0\r\nm=audio 3480 UDP/TLS/RTP/SAVPF 111\r\na=rtpmap:111 opus/48000/2\r\na=setup:actpass\r\n";

    private const ANSWER = "v=0\r\no=- 99 2 IN IP4 127.0.0.1\r\ns=-\r\nt=0 0\r\nm=audio 9 UDP/TLS/RTP/SAVPF 111\r\na=rtpmap:111 opus/48000/2\r\na=setup:active\r\n";

    /** Graph error to return for POST /calls (null = success). */
    private ?array $callsError = null;

    private ?array $acceptError = null;

    protected function setUp(): void
    {
        parent::setUp();
        // Replace the base fake with one that understands /calls and /call_permissions.
        Http::swap(new Factory(app('events')));
        $counter = 0;
        Http::fake([
            'graph.facebook.com/*' => function ($request) use (&$counter) {
                $body = json_decode($request->body(), true);
                $this->graphCalls[] = ['method' => $request->method(), 'url' => $request->url(), 'body' => $body];
                $path = (string) parse_url($request->url(), PHP_URL_PATH);
                if (str_ends_with($path, '/messages')) {
                    return Http::response(['messaging_product' => 'whatsapp', 'messages' => [['id' => 'wamid.OUT'.(++$counter)]]]);
                }
                if (str_ends_with($path, '/call_permissions')) {
                    return Http::response(['permission' => ['status' => 'no_permission']]);
                }
                if (str_ends_with($path, '/calls')) {
                    $action = $body['action'] ?? null;
                    if ($action === 'connect') {
                        return $this->callsError ? Http::response(['error' => $this->callsError], 400)
                            : Http::response(['messaging_product' => 'whatsapp', 'calls' => [['id' => 'wacid.OUT1']]]);
                    }
                    if ($action === 'accept' && $this->acceptError) {
                        return Http::response(['error' => $this->acceptError], 400);
                    }
                }

                return Http::response(['success' => true]);
            },
        ]);
    }

    public function test_incoming_call_offer_is_stored_and_browser_answer_is_sent_to_meta(): void
    {
        $this->createTenant();
        Event::fake([CallUpdated::class]);

        $this->webhook($this->callPayload([[
            'id' => 'wacid.IN1', 'from' => '919876543210', 'to' => '919000000000', 'event' => 'connect', 'direction' => 'USER_INITIATED',
            'timestamp' => (string) now()->timestamp, 'session' => ['sdp_type' => 'offer', 'sdp' => self::OFFER],
        ]]))->assertOk();

        Tenant::set($this->business->id);
        $call = Call::firstOrFail();
        $this->assertSame('incoming', $call->direction);
        $this->assertSame('ringing', $call->status);
        $this->assertSame(self::OFFER, $call->offer_sdp);
        $this->assertSame('Asha', $call->contact->name);
        $this->assertTrue($call->conversation->isWindowOpen());
        Tenant::set(null);

        // Realtime payload carries the offer for the ringing browser.
        Event::assertDispatched(CallUpdated::class, fn (CallUpdated $e) => $e->broadcastAs() === 'call.updated'
            && $e->businessId === $this->business->id
            && ($e->payload['call']['id'] ?? null) === $call->id
            && ($e->payload['call']['direction'] ?? null) === 'inbound'
            && ($e->payload['call']['offer_sdp'] ?? null) === self::OFFER);

        // Polling fallback exposes the offer too.
        $this->api()->getJson("/api/v1/calling/calls/{$call->id}")->assertOk()
            ->assertJsonPath('data.status', 'ringing')->assertJsonPath('data.offer_sdp', self::OFFER);

        // Answer requires the browser's SDP.
        $this->api()->postJson("/api/v1/calling/calls/{$call->id}/answer", [])->assertStatus(422);

        $this->graphCalls = [];
        $this->api()->postJson("/api/v1/calling/calls/{$call->id}/answer", ['sdp' => self::ANSWER])->assertOk()
            ->assertJsonPath('data.status', 'answered')
            ->assertJsonPath('data.agent.id', $this->owner->id)
            ->assertJsonPath('data.offer_sdp', null);

        $actions = collect($this->graphCalls)->filter(fn ($c) => str_ends_with(parse_url($c['url'], PHP_URL_PATH), '/111222333/calls'));
        $this->assertSame(['pre_accept', 'accept'], $actions->pluck('body.action')->values()->all());
        foreach ($actions as $c) {
            $this->assertSame('whatsapp', $c['body']['messaging_product']);
            $this->assertSame('wacid.IN1', $c['body']['call_id']);
            $this->assertSame(['sdp_type' => 'answer', 'sdp' => self::ANSWER], $c['body']['session']);
        }

        // Customer hangs up: call ends, SDPs are dropped, the thread gets a call activity line.
        $this->webhook($this->callPayload([[
            'id' => 'wacid.IN1', 'event' => 'terminate', 'status' => 'COMPLETED', 'duration' => 42, 'timestamp' => (string) now()->timestamp,
        ]]))->assertOk();
        Tenant::set($this->business->id);
        $call->refresh();
        $this->assertSame('ended', $call->status);
        $this->assertSame(42, $call->duration_seconds);
        $this->assertNull($call->offer_sdp);
        $this->assertSame(1, Message::where('conversation_id', $call->conversation_id)->where('text', 'like', '%call%')->count());
    }

    public function test_meta_refusing_accept_keeps_call_ringing(): void
    {
        $this->createTenant();
        $this->webhook($this->callPayload([[
            'id' => 'wacid.IN2', 'from' => '919876543210', 'event' => 'connect', 'timestamp' => (string) now()->timestamp,
            'session' => ['sdp_type' => 'offer', 'sdp' => self::OFFER],
        ]]))->assertOk();
        Tenant::set($this->business->id);
        $call = Call::firstOrFail();
        Tenant::set(null);

        $this->acceptError = ['message' => 'Call not found', 'code' => 138004];
        $this->api()->postJson("/api/v1/calling/calls/{$call->id}/answer", ['sdp' => self::ANSWER])->assertStatus(400);
        $this->assertSame('ringing', Call::withoutGlobalScopes()->find($call->id)->status);
    }

    public function test_declining_a_ringing_call_rejects_it_at_meta(): void
    {
        $this->createTenant();
        $this->webhook($this->callPayload([[
            'id' => 'wacid.IN3', 'from' => '919876543210', 'event' => 'connect', 'timestamp' => (string) now()->timestamp,
            'session' => ['sdp_type' => 'offer', 'sdp' => self::OFFER],
        ]]))->assertOk();
        Tenant::set($this->business->id);
        $call = Call::firstOrFail();
        Tenant::set(null);

        $this->graphCalls = [];
        $this->api()->postJson("/api/v1/calling/calls/{$call->id}/end")->assertOk()->assertJsonPath('data.status', 'rejected');
        $this->assertSame([['call_id' => 'wacid.IN3', 'action' => 'reject']], collect($this->graphCalls)
            ->map(fn ($c) => ['call_id' => $c['body']['call_id'] ?? null, 'action' => $c['body']['action'] ?? null])->values()->all());

        // Meta's terminate echo doesn't double-log the call.
        $this->webhook($this->callPayload([['id' => 'wacid.IN3', 'event' => 'terminate', 'status' => 'FAILED']]))->assertOk();
        Tenant::set($this->business->id);
        $this->assertSame('rejected', $call->fresh()->status);
        $this->assertSame(1, Message::where('conversation_id', $call->conversation_id)->where('text', 'like', '%call%')->count());
    }

    public function test_outgoing_call_sends_offer_and_stores_meta_answer_from_webhook(): void
    {
        $this->createTenant();
        $this->business->update(['calling_enabled' => true]);
        $contact = $this->contact();
        Event::fake([CallUpdated::class]);

        $this->graphCalls = [];
        $res = $this->api()->postJson('/api/v1/calling/initiate', ['contact_id' => $contact->id, 'sdp' => self::OFFER])->assertOk()
            ->assertJsonPath('data.permission_requested', false)
            ->assertJsonPath('data.call.direction', 'outbound')
            ->assertJsonPath('data.call.status', 'ringing')
            ->assertJsonPath('data.call.meta_call_id', 'wacid.OUT1')
            ->assertJsonPath('data.call.answer_sdp', null);
        $callId = $res->json('data.call.id');

        $connect = collect($this->graphCalls)->first(fn ($c) => str_ends_with(parse_url($c['url'], PHP_URL_PATH), '/111222333/calls'));
        $this->assertSame([
            'messaging_product' => 'whatsapp', 'to' => '919876543210', 'action' => 'connect',
            'session' => ['sdp_type' => 'offer', 'sdp' => self::OFFER],
        ], $connect['body']);

        // Meta's answer arrives while the customer's phone rings: stored + broadcast, not yet answered.
        $this->webhook($this->callPayload([[
            'id' => 'wacid.OUT1', 'to' => '919876543210', 'event' => 'connect', 'direction' => 'BUSINESS_INITIATED',
            'timestamp' => (string) now()->timestamp, 'session' => ['sdp_type' => 'answer', 'sdp' => self::ANSWER],
        ]]))->assertOk();

        Tenant::set($this->business->id);
        $call = Call::findOrFail($callId);
        $this->assertSame(self::ANSWER, $call->answer_sdp);
        $this->assertSame('ringing', $call->status);
        $this->assertSame(1, Call::count());
        Tenant::set(null);

        Event::assertDispatched(CallUpdated::class, fn (CallUpdated $e) => ($e->payload['call']['id'] ?? null) === $callId
            && ($e->payload['call']['answer_sdp'] ?? null) === self::ANSWER
            && ($e->payload['sdp'] ?? null) === self::ANSWER && ($e->payload['sdp_type'] ?? null) === 'answer');

        $this->api()->getJson("/api/v1/calling/calls/{$callId}")->assertOk()
            ->assertJsonPath('data.answer_sdp', self::ANSWER)->assertJsonPath('data.answered_at', null);

        // The real pickup: ACCEPTED call status.
        $this->webhook($this->callStatusPayload('wacid.OUT1', 'ACCEPTED'))->assertOk();
        $this->api()->getJson("/api/v1/calling/calls/{$callId}")->assertOk()
            ->assertJsonPath('data.status', 'answered')->assertJsonPath('data.answer_sdp', self::ANSWER);

        // Agent hangs up.
        $this->graphCalls = [];
        $this->api()->postJson("/api/v1/calling/calls/{$callId}/end")->assertOk()
            ->assertJsonPath('data.status', 'ended')->assertJsonPath('data.answer_sdp', null);
        $this->assertSame('terminate', $this->graphCalls[0]['body']['action']);
        $this->assertNull(Call::withoutGlobalScopes()->find($callId)->answer_sdp);
    }

    public function test_cancelling_an_unanswered_outgoing_call_is_missed(): void
    {
        $this->createTenant();
        $this->business->update(['calling_enabled' => true]);
        $contact = $this->contact();
        $callId = $this->api()->postJson('/api/v1/calling/initiate', ['contact_id' => $contact->id, 'sdp' => self::OFFER])->assertOk()->json('data.call.id');

        $this->api()->postJson("/api/v1/calling/calls/{$callId}/end")->assertOk()->assertJsonPath('data.status', 'missed');
    }

    public function test_missing_call_permission_sends_permission_request_instead(): void
    {
        $this->createTenant();
        $this->business->update(['calling_enabled' => true]);
        $contact = $this->contact();
        $this->callsError = ['message' => 'No approved call permission from the recipient', 'code' => 138006];

        $this->api()->postJson('/api/v1/calling/initiate', ['contact_id' => $contact->id, 'sdp' => self::OFFER])->assertOk()
            ->assertJsonPath('data.permission_requested', true)
            ->assertJsonPath('data.call', null);

        $request = collect($this->graphCalls)->first(fn ($c) => str_ends_with(parse_url($c['url'], PHP_URL_PATH), '/messages'));
        $this->assertSame('call_permission_request', $request['body']['interactive']['type']);
        $this->assertSame(0, Call::withoutGlobalScopes()->count());
    }

    public function test_meta_placement_error_marks_call_failed_with_readable_reason(): void
    {
        $this->createTenant();
        $this->business->update(['calling_enabled' => true]);
        $contact = $this->contact();
        $this->callsError = ['message' => 'Receiver uncallable', 'code' => 138001];

        $this->api()->postJson('/api/v1/calling/initiate', ['contact_id' => $contact->id, 'sdp' => self::OFFER])->assertOk()
            ->assertJsonPath('data.call.status', 'failed')
            ->assertJsonPath('data.call.error', "This contact can't receive WhatsApp calls: their number isn't on WhatsApp or their app doesn't support calling.");
    }

    public function test_answering_requires_operator_role_and_tenant_scope(): void
    {
        $this->createTenant();
        $this->webhook($this->callPayload([[
            'id' => 'wacid.IN4', 'from' => '919876543210', 'event' => 'connect', 'timestamp' => (string) now()->timestamp,
            'session' => ['sdp_type' => 'offer', 'sdp' => self::OFFER],
        ]]))->assertOk();
        Tenant::set($this->business->id);
        $callId = Call::firstOrFail()->id;
        Tenant::set(null);

        // A viewer in the same business can't answer.
        $viewer = User::create(['name' => 'Viewer', 'email' => uniqid('v').'@example.com', 'password' => 'Password123', 'is_email_verified' => true]);
        BusinessUser::create(['business_id' => $this->business->id, 'user_id' => $viewer->id, 'roles' => ['dashboard_viewer'], 'accepted_at' => now()]);
        $viewer->update(['current_business_id' => $this->business->id]);
        $t = $viewer->createToken('test');
        $t->accessToken->forceFill(['business_id' => $this->business->id])->save();
        $this->withHeaders(['Authorization' => 'Bearer '.$t->plainTextToken, 'Accept' => 'application/json'])
            ->postJson("/api/v1/calling/calls/{$callId}/answer", ['sdp' => self::ANSWER])->assertForbidden();

        // Another tenant can't see it.
        $this->createTenant();
        $this->app['auth']->forgetGuards(); // the test app caches the last authenticated user
        $this->api()->getJson("/api/v1/calling/calls/{$callId}")->assertNotFound();
        $this->api()->postJson("/api/v1/calling/calls/{$callId}/answer", ['sdp' => self::ANSWER])->assertNotFound();
    }

    public function test_oversized_sdp_is_left_out_of_the_broadcast(): void
    {
        $this->createTenant();
        Event::fake([CallUpdated::class]);
        $big = self::OFFER.str_repeat("a=candidate:1 1 udp 2122260223 10.0.0.1 50000 typ host\r\n", 200);
        $this->webhook($this->callPayload([[
            'id' => 'wacid.IN5', 'from' => '919876543210', 'event' => 'connect', 'timestamp' => (string) now()->timestamp,
            'session' => ['sdp_type' => 'offer', 'sdp' => $big],
        ]]))->assertOk();

        Event::assertDispatched(CallUpdated::class, fn (CallUpdated $e) => ($e->payload['sdp_omitted'] ?? false) === true && $e->payload['call']['offer_sdp'] === null);
        Tenant::set($this->business->id);
        $callId = Call::firstOrFail()->id;
        Tenant::set(null);
        $this->api()->getJson("/api/v1/calling/calls/{$callId}")->assertOk()->assertJsonPath('data.offer_sdp', $big);
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    /** A contact with an open 24h window (they messaged in). */
    private function contact(): Contact
    {
        $this->webhook($this->inboundPayload('919876543210', 'wamid.IN'.uniqid(), ['type' => 'text', 'text' => ['body' => 'Hi']]))->assertOk();
        Tenant::set($this->business->id);
        $contact = Contact::where('wa_id', '919876543210')->firstOrFail();
        Tenant::set(null);

        return $contact;
    }

    private function callPayload(array $calls): array
    {
        return ['object' => 'whatsapp_business_account', 'entry' => [['id' => '444555666', 'changes' => [['field' => 'calls', 'value' => [
            'messaging_product' => 'whatsapp',
            'metadata' => ['display_phone_number' => '919000000000', 'phone_number_id' => '111222333'],
            'contacts' => [['profile' => ['name' => 'Asha'], 'wa_id' => '919876543210']],
            'calls' => $calls,
        ]]]]]];
    }

    private function callStatusPayload(string $metaCallId, string $status): array
    {
        return ['object' => 'whatsapp_business_account', 'entry' => [['id' => '444555666', 'changes' => [['field' => 'calls', 'value' => [
            'messaging_product' => 'whatsapp',
            'metadata' => ['display_phone_number' => '919000000000', 'phone_number_id' => '111222333'],
            'statuses' => [['id' => $metaCallId, 'type' => 'call', 'status' => $status, 'timestamp' => (string) now()->timestamp, 'recipient_id' => '919876543210']],
        ]]]]]];
    }
}
