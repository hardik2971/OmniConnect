<?php

namespace App\Services\Calling;

use App\Events\Realtime\CallUpdated;
use App\Exceptions\WhatsAppException;
use App\Jobs\Calling\TranscribeCall;
use App\Models\Business;
use App\Models\BusinessUser;
use App\Models\Call;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\NotificationPreference;
use App\Models\User;
use App\Services\Contacts\ContactService;
use App\Services\Inbox\ChannelAccess;
use App\Services\Inbox\ConversationService;
use App\Services\Inbox\OutboundMessageService;
use App\Services\Notifications\NotificationService;
use App\Services\WhatsApp\WhatsAppCloudService;
use App\Support\Phone;
use App\Support\Realtime;
use App\Support\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * WhatsApp Business Calling (Cloud API): settings, readiness, business-initiated calls (needs the user's
 * call permission), answering/ending user-initiated calls, and the `calls` webhook.
 *
 * Media is negotiated by the agent's browser (WebRTC) and relayed through Graph `/{phone_number_id}/calls`:
 *  - user-initiated: the `connect` webhook carries the caller's SDP offer (stored as offer_sdp). The browser builds
 *    an SDP answer and posts it to /calls/{id}/answer, which sends `pre_accept` + `accept` with it to Meta.
 *  - business-initiated: the browser builds the SDP offer and posts it to /initiate, which sends `action: connect`.
 *    Meta returns the customer's SDP answer in a `connect` webhook (stored as answer_sdp) while their phone rings;
 *    the call only counts as answered on the ACCEPTED status / `accept` event (the real pickup).
 * Both SDPs ride along in the `call.updated` broadcast and in GET /calling/calls/{id} (polling fallback).
 */
class CallService
{
    public const ACTIVE = ['initiated', 'ringing', 'answered'];

    public const TERMINAL = ['ended', 'missed', 'rejected', 'failed'];

    /** Reverb rejects broadcast requests over ~10 KB; larger SDPs are left for the browser to fetch. */
    private const MAX_BROADCAST_BYTES = 8000;

    // Meta calling error codes (Cloud API calling troubleshooting).
    private const ERR_CALLING_NOT_ENABLED = 138000;

    private const ERR_RECEIVER_UNCALLABLE = 138001;

    private const ERR_NO_CALL_PERMISSION = 138006;

    private const ERR_PERMISSION_REQUEST_LIMIT = 138009;

    private const ERR_CONNECTED_CALL_LIMIT = 138012;

    private const ERR_PERMISSION_ALREADY_PERMANENT = 138017;

    private const ERR_PREREQUISITES_NOT_MET = 138018;

    public function __construct(
        private WhatsAppCloudService $cloud,
        private ConversationService $conversations,
    ) {}

    public function format(Call $c): array
    {
        $c->loadMissing(['contact:id,name,wa_id', 'user:id,name']);
        $active = in_array($c->status, self::ACTIVE, true);

        return [
            'id' => $c->id,
            'conversation_id' => $c->conversation_id,
            'contact_id' => $c->contact_id,
            'direction' => $c->direction === 'incoming' ? 'inbound' : 'outbound',
            'status' => $c->status,
            'meta_call_id' => $c->meta_call_id,
            'contact' => $c->contact ? ['id' => $c->contact->id, 'name' => $c->contact->name, 'phone' => '+'.$c->contact->wa_id] : null,
            'agent' => $c->user ? ['id' => $c->user->id, 'name' => $c->user->name] : null,
            // The caller's offer: needed by the browser until the call is answered.
            'offer_sdp' => in_array($c->status, ['ringing', 'initiated'], true) && $c->direction === 'incoming' ? $c->offer_sdp : null,
            // Meta's answer to our outbound offer: needed by the browser while the call is live.
            'answer_sdp' => $active && $c->direction === 'outgoing' ? $c->answer_sdp : null,
            'duration_seconds' => $c->duration_seconds,
            'started_at' => $c->started_at?->toIso8601String(),
            'answered_at' => $c->answered_at?->toIso8601String(),
            'ended_at' => $c->ended_at?->toIso8601String(),
            'end_reason' => $c->end_reason,
            'error' => $c->error,
            'transcript_status' => $c->transcript_status,
            'created_at' => $c->created_at?->toIso8601String(),
        ];
    }

    /** The browser's recording of a finished call, one file per side. Kept only until it is written out. */
    public function transcribe(Business $b, Call $c, User $user, array $files): void
    {
        $why = match (true) {
            ! $b->call_transcripts_enabled => 'Writing out calls is switched off.',
            ! CallTranscriber::key() => 'Writing out calls is not set up on this server.',
            $c->user_id !== $user->id => 'Only the person who took the call can send its recording.',
            in_array($c->status, self::ACTIVE, true) || ! $c->answered_at || $c->answered_at->lt(now()->subHours(6)) => 'This call can\'t be written out.',
            $c->transcript_status !== null => 'This call was already sent.',
            default => null,
        };
        if ($why) {
            throw new WhatsAppException($why, null, 409);
        }
        $paths = [];
        foreach ($files as $speaker => $file) {
            $ext = match (true) {
                str_contains((string) $file->getMimeType(), 'mp4') => 'mp4',
                str_contains((string) $file->getMimeType(), 'ogg') => 'ogg',
                str_contains((string) $file->getMimeType(), 'wav') => 'wav',
                default => 'webm',
            };
            $paths[$speaker] = $file->storeAs('call-recordings', $c->id.'-'.$speaker.'.'.$ext, 'local');
        }
        $c->update(['transcript_status' => 'working']);
        TranscribeCall::dispatch($b->id, $c->id, $paths);
    }

    // ── Settings ─────────────────────────────────────────────────────────────

    public function settings(Business $b): array
    {
        $remote = null;
        $remoteError = null;
        if ($b->phone_number_id && $b->access_token) {
            try {
                $remote = $this->cloud->graph($b, 'GET', $b->phone_number_id.'/settings')['calling'] ?? null;
            } catch (WhatsAppException $e) {
                $remoteError = $e->getMessage();
            }
        }

        return [
            'calling_enabled' => (bool) $b->calling_enabled,
            'calling_language' => $b->calling_language,
            'call_auto_assign_user_id' => $b->call_auto_assign_user_id,
            'call_transcripts_enabled' => (bool) $b->call_transcripts_enabled,
            'can_transcribe' => (bool) CallTranscriber::key(),
            'meta' => $remote,
            'meta_error' => $remoteError,
            'connected' => (bool) ($b->phone_number_id && $b->access_token),
        ];
    }

    public function updateSettings(Business $b, array $data): array
    {
        if (array_key_exists('call_auto_assign_user_id', $data) && $data['call_auto_assign_user_id']) {
            $ok = BusinessUser::where('business_id', $b->id)->where('user_id', $data['call_auto_assign_user_id'])->where('is_active', true)->exists();
            if (! $ok) {
                throw ValidationException::withMessages(['call_auto_assign_user_id' => 'The selected user is not an active member.']);
            }
        }
        if (array_key_exists('calling_enabled', $data) || isset($data['call_icon_visibility']) || isset($data['callback_permission_status'])) {
            if (! $b->phone_number_id || ! $b->access_token) {
                throw WhatsAppException::notConnected();
            }
            $calling = array_filter([
                'status' => array_key_exists('calling_enabled', $data) ? ($data['calling_enabled'] ? 'ENABLED' : 'DISABLED') : null,
                'call_icon_visibility' => $data['call_icon_visibility'] ?? null,
                'callback_permission_status' => $data['callback_permission_status'] ?? null,
            ]);
            $this->cloud->graph($b, 'POST', $b->phone_number_id.'/settings', ['calling' => $calling]);
        }
        if (! empty($data['call_transcripts_enabled']) && ! CallTranscriber::key()) {
            throw ValidationException::withMessages(['call_transcripts_enabled' => 'Writing out calls is not set up on this server.']);
        }
        $b->update(array_intersect_key($data, array_flip(['calling_enabled', 'calling_language', 'call_auto_assign_user_id', 'call_transcripts_enabled'])));

        return $this->settings($b->fresh());
    }

    public function permissions(User $user): array
    {
        $calls = $user->hasAnyRole(['operator']);
        // The member's own call settings (Settings › Notifications): whether new inbound calls ring them, and the ringtone.
        $pref = ($businessId = Tenant::id())
            ? NotificationPreference::withoutGlobalScopes()->where('business_id', $businessId)->where('user_id', $user->id)->first()
            : null;

        return [
            'can_view_calls' => $calls || $user->hasAnyRole(['dashboard_viewer']),
            'can_make_calls' => $calls,
            'can_answer_calls' => $calls,
            'can_manage_settings' => $user->hasAnyRole([]),
            'available_to_take_calls' => $pref?->available_to_take_calls ?? true,
            'call_sound' => $pref?->call_sound ?? true,
            // The browser records a call only when this is on.
            'transcribe_calls' => $calls && Business::whereKey($businessId)->value('call_transcripts_enabled') && CallTranscriber::key(),
        ];
    }

    /**
     * Members rung for a new inbound call: active, accepted members who can answer calls (owner, administrator,
     * operator) and have not turned off "Available to take calls". No preference row means available.
     *
     * @return list<string>
     */
    public function availableAgentIds(string $businessId): array
    {
        $members = BusinessUser::where('business_id', $businessId)->where('is_active', true)->whereNotNull('accepted_at')->get()
            ->filter(fn ($m) => array_intersect((array) $m->roles, ['owner', 'administrator', 'operator']))->pluck('user_id')->values();
        $unavailable = NotificationPreference::withoutGlobalScopes()->where('business_id', $businessId)
            ->whereIn('user_id', $members->all())->where('available_to_take_calls', false)->pluck('user_id')->all();

        return $members->reject(fn ($id) => in_array($id, $unavailable, true))->values()->all();
    }

    public function readiness(Business $b): array
    {
        $connected = (bool) ($b->phone_number_id && $b->access_token);
        $remote = null;
        if ($connected) {
            try {
                $remote = $this->cloud->graph($b, 'GET', $b->phone_number_id.'/settings')['calling'] ?? null;
            } catch (WhatsAppException) {
                $remote = null;
            }
        }
        $checks = [
            ['key' => 'connected', 'label' => 'WhatsApp number connected', 'ok' => $connected, 'hint' => $connected ? null : 'Connect your WhatsApp Business Account first.'],
            ['key' => 'enabled', 'label' => 'Calling enabled on the number', 'ok' => ($remote['status'] ?? ($b->calling_enabled ? 'ENABLED' : 'DISABLED')) === 'ENABLED', 'hint' => 'Turn calling on in calling settings.'],
            ['key' => 'quality', 'label' => 'Messaging limit tier allows calling', 'ok' => ! in_array($b->messaging_limit_tier, ['TIER_50', 'TIER_250'], true), 'hint' => 'Meta requires at least the 1K messaging limit tier for calling.'],
        ];

        return ['ready' => ! in_array(false, array_column($checks, 'ok'), true), 'checks' => $checks];
    }

    // ── Calls ────────────────────────────────────────────────────────────────

    /**
     * Business-initiated call. With the browser's SDP offer the call is placed straight away (`action: connect`);
     * when Meta answers that the customer hasn't granted call permission (138006) an interactive
     * call-permission request is sent instead (only inside the 24h window, the only place Meta delivers it).
     * Without an SDP this only checks permission and asks for it when missing.
     */
    public function initiate(Business $b, Contact $contact, ?string $sdp, User $actor): array
    {
        if (! $b->phone_number_id || ! $b->access_token) {
            throw WhatsAppException::notConnected();
        }
        if (! $b->calling_enabled) {
            throw ValidationException::withMessages(['calling' => 'Calling is disabled for this business. Enable it in calling settings.']);
        }
        if ($contact->is_blocked) {
            throw ValidationException::withMessages(['calling' => 'This contact is blocked. Unblock them to place a call.']);
        }
        if (! $contact->wa_id) {
            throw ValidationException::withMessages(['calling' => 'This contact has no WhatsApp number.']);
        }
        $conversation = $this->conversations->findOrCreateForContact($contact);

        if (! $sdp) {
            $permission = 'unknown';
            try {
                $res = $this->cloud->graph($b, 'GET', $b->phone_number_id.'/call_permissions', ['user_wa_id' => $contact->wa_id]);
                $permission = strtolower((string) ($res['permission']['status'] ?? 'no_permission'));
            } catch (WhatsAppException) {
                $permission = 'unknown';
            }
            if (! in_array($permission, ['granted', 'temporary', 'permanent'], true)) {
                return $this->requestPermission($conversation, $actor, $permission);
            }
            throw ValidationException::withMessages(['sdp' => 'An SDP offer from the browser is required to start the call.']);
        }

        // Row first, so the `connect` webhook carrying Meta's answer always has a call to land on.
        $call = Call::create([
            'business_id' => $b->id, 'conversation_id' => $conversation->id, 'contact_id' => $contact->id, 'user_id' => $actor->id,
            'direction' => 'outgoing', 'status' => 'initiated', 'started_at' => now(),
        ]);
        try {
            $res = $this->cloud->graph($b, 'POST', $b->phone_number_id.'/calls', [
                'messaging_product' => 'whatsapp', 'to' => $contact->wa_id, 'action' => 'connect',
                'session' => ['sdp_type' => 'offer', 'sdp' => self::normalizeSdp($sdp)],
            ]);
        } catch (WhatsAppException $e) {
            if ($this->isMissingPermission($e)) {
                // Meta never opened a session: drop the placeholder and ask the customer for permission instead.
                $call->delete();

                return $this->requestPermission($conversation, $actor, 'no_permission');
            }
            Log::warning('WhatsApp call placement failed', ['call_id' => $call->id, 'meta_code' => $e->metaCode, 'error' => $e->getMessage()]);
            $call->update(['status' => 'failed', 'error' => mb_substr($this->describePlacementError($e), 0, 512), 'ended_at' => now(), 'duration_seconds' => 0]);
            $this->emit($call);

            return ['call' => $this->format($call), 'permission_requested' => false, 'message' => $call->error];
        }

        $call->refresh();
        $call->meta_call_id ??= $res['calls'][0]['id'] ?? ($res['id'] ?? null);
        if ($call->status === 'initiated') {
            $call->status = 'ringing';
        }
        $call->save();
        $this->emit($call);

        return ['call' => $this->format($call), 'permission_requested' => false, 'message' => 'Calling'];
    }

    /**
     * Agent picks up an inbound call: the browser's SDP answer goes to Meta with `pre_accept` (lets media start
     * early; best effort) then `accept`. If Meta refuses `accept` the error propagates and the call stays ringing,
     * so the agent's UI tears down instead of pretending the call connected.
     */
    public function answer(Business $b, Call $call, ?string $sdp, User $actor): Call
    {
        if ($call->direction !== 'incoming' || ! in_array($call->status, ['ringing', 'initiated'], true)) {
            throw ValidationException::withMessages(['call' => 'This call can no longer be answered.']);
        }
        if (! $sdp) {
            throw ValidationException::withMessages(['sdp' => 'An SDP answer from the browser is required.']);
        }
        if ($call->meta_call_id) {
            $base = ['messaging_product' => 'whatsapp', 'call_id' => $call->meta_call_id, 'session' => ['sdp_type' => 'answer', 'sdp' => self::normalizeSdp($sdp)]];
            $path = $this->cloud->phoneNumberId($b).'/calls';
            try {
                $this->cloud->graph($b, 'POST', $path, $base + ['action' => 'pre_accept']);
            } catch (WhatsAppException $e) {
                Log::info('Meta /calls pre_accept refused; continuing with accept', ['call_id' => $call->id, 'error' => $e->getMessage()]);
            }
            $this->cloud->graph($b, 'POST', $path, $base + ['action' => 'accept']);
        }
        // Only one agent can win the pickup.
        $won = Call::whereKey($call->id)->whereIn('status', ['ringing', 'initiated'])
            ->update(['status' => 'answered', 'answered_at' => now(), 'user_id' => $actor->id]);
        $call->refresh();
        if (! $won) {
            throw ValidationException::withMessages(['call' => 'This call can no longer be answered.']);
        }
        $this->emit($call);

        return $call;
    }

    public function end(Business $b, Call $call, User $actor): Call
    {
        if (! in_array($call->status, self::ACTIVE, true)) {
            return $call;
        }
        $answered = $call->status === 'answered' || $call->answered_at !== null;
        $reject = $call->direction === 'incoming' && ! $answered;
        if ($call->meta_call_id && $b->phone_number_id && $b->access_token) {
            try {
                $this->cloud->graph($b, 'POST', $b->phone_number_id.'/calls', [
                    'messaging_product' => 'whatsapp', 'call_id' => $call->meta_call_id, 'action' => $reject ? 'reject' : 'terminate',
                ]);
            } catch (WhatsAppException $e) {
                $call->error = mb_substr($e->getMessage(), 0, 512);
            }
        }
        $call->end_reason = 'agent_hangup';
        // Unanswered outbound cancelled by the agent is a missed call, not a connected one.
        $status = $answered ? 'ended' : ($reject ? 'rejected' : 'missed');
        $this->finish($call, $status, now(), $call->user_id ?? $actor->id);

        return $call;
    }

    /** Dev helper: fakes an incoming call (local/testing only). */
    public function simulateIncoming(Business $b, Contact $contact): Call
    {
        $conversation = $this->conversations->findOrCreateForContact($contact);
        $call = Call::create([
            'business_id' => $b->id, 'conversation_id' => $conversation->id, 'contact_id' => $contact->id,
            'direction' => 'incoming', 'status' => 'ringing', 'started_at' => now(), 'meta_call_id' => null,
            'offer_sdp' => "v=0\r\no=- 0 0 IN IP4 127.0.0.1\r\ns=simulated\r\n",
        ]);
        $this->emit($call);
        $this->notifyIncoming($b, $call, $contact);

        return $call;
    }

    // ── Webhook ──────────────────────────────────────────────────────────────

    public function handleWebhook(Business $b, array $value): void
    {
        $profiles = collect($value['contacts'] ?? [])->mapWithKeys(fn ($c) => [(string) ($c['wa_id'] ?? '') => $c['profile']['name'] ?? null]);

        foreach ($value['calls'] ?? [] as $event) {
            $metaId = (string) ($event['id'] ?? '');
            if ($metaId === '') {
                continue;
            }
            $at = isset($event['timestamp']) ? Carbon::createFromTimestamp((int) $event['timestamp']) : now();
            $call = Call::where('meta_call_id', $metaId)->first();
            $kind = strtolower((string) ($event['event'] ?? ''));
            $sdpType = strtolower((string) ($event['session']['sdp_type'] ?? ''));
            $sdp = $event['session']['sdp'] ?? null;

            switch ($kind) {
                // `connect` means two things: USER_INITIATED → a new inbound call carrying the caller's offer;
                // BUSINESS_INITIATED → Meta's answer to our offer, sent while the customer's phone still rings.
                case 'connect':
                    if ($call) {
                        if ($call->direction === 'outgoing' && $sdpType === 'answer' && $sdp) {
                            // Not answered yet: the real pickup is the ACCEPTED status / `accept` event.
                            $call->update(['answer_sdp' => $sdp]);
                            $this->emit($call, ['sdp' => $sdp, 'sdp_type' => 'answer']);
                        } elseif ($call->direction === 'outgoing') {
                            Log::warning('Outbound call connect event without an answer SDP; audio will be silent', ['meta_call_id' => $metaId]);
                        }
                        break;
                    }
                    // Only a USER_INITIATED offer is truly inbound; an answer with no row is an outbound race.
                    if ($sdpType !== 'offer' || ! $sdp) {
                        Log::info('Call connect event with no matching call and no inbound offer ignored', ['meta_call_id' => $metaId, 'sdp_type' => $sdpType]);
                        break;
                    }
                    $from = Phone::digits($event['from'] ?? '');
                    if ($from === '') {
                        break;
                    }
                    [$contact] = app(ContactService::class)->findOrCreateInbound($b->id, $from, $profiles[$from] ?? null);
                    $conversation = $this->conversations->findOrCreateForContact($contact);
                    $call = Call::create([
                        'business_id' => $b->id, 'conversation_id' => $conversation->id, 'contact_id' => $contact->id,
                        'direction' => 'incoming', 'status' => 'ringing', 'meta_call_id' => $metaId,
                        'offer_sdp' => $sdp, 'started_at' => $at,
                        'user_id' => $b->call_auto_assign_user_id,
                    ]);
                    // A customer call opens the 24h window like a message does.
                    $this->conversations->recordInbound($conversation, $at);
                    $this->emit($call);
                    $this->notifyIncoming($b, $call, $contact);
                    break;

                case 'accept':
                case 'in_progress':
                    if (! $call || ! in_array($call->status, self::ACTIVE, true)) {
                        break;
                    }
                    $updates = [];
                    if ($kind === 'accept' && $call->status !== 'answered') {
                        $updates += ['status' => 'answered', 'answered_at' => $call->answered_at ?? $at];
                    }
                    if ($call->direction === 'outgoing' && $sdpType === 'answer' && $sdp && $call->answer_sdp !== $sdp) {
                        $updates['answer_sdp'] = $sdp;
                    }
                    if ($updates) {
                        $call->update($updates);
                        $this->emit($call, isset($updates['answer_sdp']) ? ['sdp' => $sdp, 'sdp_type' => 'answer'] : []);
                    }
                    break;

                case 'terminate':
                case 'reject':
                case 'fail':
                    if (! $call || ! in_array($call->status, self::ACTIVE, true)) {
                        break;
                    }
                    $metaStatus = strtoupper((string) ($event['status'] ?? ''));
                    $answered = $call->answered_at !== null || $metaStatus === 'COMPLETED';
                    $status = match (true) {
                        $kind === 'reject' => 'rejected',
                        $kind === 'fail', ($metaStatus === 'FAILED' && ! $answered) => 'failed',
                        $answered => 'ended',
                        default => 'missed',
                    };
                    $end = isset($event['end_time']) ? Carbon::createFromTimestamp((int) $event['end_time']) : $at;
                    $duration = isset($event['duration']) ? (int) $event['duration'] : null;
                    $this->finish($call, $status, $end, $call->user_id, $duration);
                    break;

                default:
                    Log::info('WhatsApp call event received', ['event' => $kind, 'meta_call_id' => $metaId]);
            }
        }

        foreach ($value['statuses'] ?? [] as $s) {
            if (($s['type'] ?? 'call') !== 'call') {
                continue;
            }
            $call = Call::where('meta_call_id', $s['id'] ?? '')->first();
            if (! $call || ! in_array($call->status, self::ACTIVE, true)) {
                continue;
            }
            $status = strtoupper((string) ($s['status'] ?? ''));
            $at = isset($s['timestamp']) ? Carbon::createFromTimestamp((int) $s['timestamp']) : now();
            match ($status) {
                'RINGING' => $call->status === 'initiated' ? $call->update(['status' => 'ringing']) : null,
                // The WhatsApp user picked up our outbound call: this is what starts the agent's timer.
                'ACCEPTED' => $call->status !== 'answered' ? $call->update(['status' => 'answered', 'answered_at' => $call->answered_at ?? $at]) : null,
                'REJECTED' => $this->finish($call, 'rejected', $at, $call->user_id),
                'FAILED' => $this->finish($call, 'failed', $at, $call->user_id),
                default => null,
            };
            if ($call->wasChanged() && in_array($call->status, self::ACTIVE, true)) {
                $this->emit($call);
            }
        }
    }

    public function handlePermissionReply(Business $b, Contact $contact, array $reply): void
    {
        Realtime::emit(new CallUpdated($b->id, [
            'type' => 'permission',
            'contact_id' => $contact->id,
            'response' => $reply['response'] ?? null,
            'expires_at' => isset($reply['expiration_timestamp']) ? Carbon::createFromTimestamp((int) $reply['expiration_timestamp'])->toIso8601String() : null,
        ]));
    }

    // ── internals ────────────────────────────────────────────────────────────

    /** Request input is trimmed by middleware, but every SDP line (the last included) must end with CRLF. */
    public static function normalizeSdp(string $sdp): string
    {
        return preg_replace("/\r?\n/", "\r\n", rtrim($sdp))."\r\n";
    }

    /** Sends the interactive call-permission request, which Meta only delivers inside the 24h window. */
    private function requestPermission(Conversation $conversation, User $actor, string $permission): array
    {
        if (! $conversation->isWindowOpen()) {
            throw ValidationException::withMessages(['calling' => "This contact hasn't messaged you in the last 24 hours, so WhatsApp won't deliver a call-permission request. Ask them to send you a message first, then call again."]);
        }
        $msg = app(OutboundMessageService::class)->sendInteractive($conversation, [
            'type' => 'call_permission_request',
            'action' => ['name' => 'call_permission_request'],
            'body' => ['text' => "We'd like to call you on WhatsApp. Tap Allow to let us call you."],
        ], $actor, 'user');

        return ['call' => null, 'permission_requested' => true, 'permission' => $permission, 'message_id' => $msg->id,
            'message' => $msg->status === 'failed' ? $msg->error_message : 'Call permission requested from the customer. Call again once they allow it.'];
    }

    private function isMissingPermission(WhatsAppException $e): bool
    {
        if ($e->metaCode === self::ERR_NO_CALL_PERMISSION) {
            return true;
        }
        $m = $e->getMessage();

        return (bool) preg_match('/no approved call permission/i', $m)
            || (preg_match('/call permission/i', $m) && preg_match('/not (?:approved|granted)/i', $m));
    }

    /** Meta's /calls rejection as something an agent can act on. */
    private function describePlacementError(WhatsAppException $e): string
    {
        return match ($e->metaCode) {
            self::ERR_CALLING_NOT_ENABLED => 'WhatsApp calling is not enabled for this phone number. Turn it on in calling settings, then try again.',
            self::ERR_RECEIVER_UNCALLABLE => "This contact can't receive WhatsApp calls: their number isn't on WhatsApp or their app doesn't support calling.",
            self::ERR_PERMISSION_REQUEST_LIMIT => "You've already asked this contact for call permission recently. WhatsApp allows only a couple of requests per contact; the limit resets once a call connects.",
            self::ERR_CONNECTED_CALL_LIMIT => "You've hit WhatsApp's limit on connected calls with this contact for the last 24 hours. Message them in the meantime.",
            self::ERR_PERMISSION_ALREADY_PERMANENT => 'This contact has already given permanent call permission. Place the call again.',
            self::ERR_PREREQUISITES_NOT_MET => "Calling isn't fully configured for this number on Meta's side (calls webhook prerequisites are missing).",
            100 => "Outbound calling isn't active for this number yet. WhatsApp enables business-initiated calls once the messaging limit reaches 2,000+ conversations per day; customers can still call you.",
            default => $e->getMessage(),
        };
    }

    private function finish(Call $call, string $status, Carbon $endedAt, ?string $userId, ?int $duration = null): void
    {
        // Claim the terminal transition so the webhook echo and the agent's hang-up don't both log the call.
        $won = Call::whereKey($call->id)->whereIn('status', self::ACTIVE)->update(['status' => $status]);
        if (! $won) {
            $call->refresh();

            return;
        }
        $duration ??= $call->answered_at ? max(0, (int) $call->answered_at->diffInSeconds($endedAt)) : 0;
        // Stored SDPs die with the call: they can't be reused and describe the caller's network.
        $call->forceFill([
            'status' => $status, 'ended_at' => $endedAt, 'duration_seconds' => $duration, 'user_id' => $userId,
            'error' => $call->error, 'offer_sdp' => null, 'answer_sdp' => null,
            'end_reason' => $call->end_reason ?? match ($status) {
                'ended' => 'customer_hangup', 'rejected' => 'rejected', 'failed' => 'failed', default => 'no_answer',
            },
        ])->save();
        $conversation = $call->conversation;
        if ($conversation) {
            $this->conversations->logActivity($conversation, 'call', [
                'call_id' => $call->id, 'direction' => $call->direction, 'status' => $status, 'duration' => $duration,
            ], $userId, $userId ? (User::find($userId)?->name ?? 'Agent') : 'WhatsApp');
        }
        $this->emit($call);
    }

    private function emit(Call $call, array $extra = []): void
    {
        $payload = ['call' => $this->format($call)] + $extra;
        if (strlen((string) json_encode($payload)) > self::MAX_BROADCAST_BYTES) {
            // Too big for the websocket: the browser fetches GET /calling/calls/{id} when it sees sdp_omitted.
            $payload['call']['offer_sdp'] = null;
            $payload['call']['answer_sdp'] = null;
            unset($payload['sdp']);
            $payload['sdp_omitted'] = true;
        }
        // Only to the members who may open the call's chat, each on their own channel (not the tenant channel).
        if ($userIds = $this->membersWhoMayOpen($call)) {
            Realtime::emit(new CallUpdated($call->business_id, $payload, $userIds));
        }
    }

    /** Active members, less teammates limited to channels that don't include the call's chat. */
    private function membersWhoMayOpen(Call $call): array
    {
        $ids = BusinessUser::where('business_id', $call->business_id)->where('is_active', true)->whereNotNull('accepted_at')->pluck('user_id')->all();
        $conversation = Conversation::withoutGlobalScopes()->withTrashed()->find($call->conversation_id);

        return $conversation ? app(ChannelAccess::class)->filterUsers($conversation, $ids) : [];
    }

    private function notifyIncoming(Business $b, Call $call, Contact $contact): void
    {
        $targets = $call->user_id ? [$call->user_id] : $this->availableAgentIds($b->id);
        $conversation = Conversation::withoutGlobalScopes()->withTrashed()->find($call->conversation_id);
        $targets = $conversation ? app(ChannelAccess::class)->filterUsers($conversation, $targets) : []; // not teammates limited to other channels
        if ($targets) {
            app(NotificationService::class)->notify($b->id, $targets, 'call', 'Incoming WhatsApp call', $contact->name ?: '+'.$contact->wa_id,
                ['conversation_id' => $call->conversation_id, 'call_id' => $call->id, 'link' => '/inbox?c='.$call->conversation_id]);
        }
    }
}
