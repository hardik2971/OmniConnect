<?php

namespace App\Services\Phone;

use App\Exceptions\WhatsAppException;
use App\Models\BusinessUser;
use App\Models\Contact;
use App\Models\PhoneCall;
use App\Models\PhoneLine;
use App\Models\User;
use App\Services\Contacts\ContactService;
use App\Services\Exotel\ExotelClient;
use App\Services\Inbox\BusinessHoursService;
use App\Services\Notifications\NotificationService;
use App\Support\Phone;
use App\Support\Tenant;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Phone lines at Exotel. Exotel can't run our call steps (no TwiML, no live AI voice), so an Exotel line does three
 * honest things: click-to-call (Exotel rings the teammate's own phone, then the customer), incoming calls through an
 * App Bazaar flow (a Passthru applet tells us about the call, a Connect applet asks us whose phones to ring), and the
 * end report with duration and recording. Exotel signs nothing: every address carries the line's own secret token.
 */
class ExotelLineService
{
    /** Exotel numbers are Indian unless written with another country code. */
    public const REGION = 'IN';

    public const MAX_RING = 10;

    /** The webhook steps: the Passthru applet, the Connect applet's dynamic URL, the status callback of click-to-call. */
    public const STEPS = ['passthru', 'connect', 'status'];

    public static function url(PhoneLine $line, string $step): string
    {
        return rtrim((string) config('app.url'), '/').'/api/v1/webhooks/exotel/'.$line->id.'/'.$line->secret('webhook_token').'/'.$step;
    }

    public static function client(PhoneLine $line): ExotelClient
    {
        return ExotelClient::fromCredentials((array) $line->credentials);
    }

    /** "+91 80471 12345", "08047112345" or "918047112345" → "+918047112345"; null when it isn't a phone number. */
    public static function e164(?string $raw, ?string $countryCode = null): ?string
    {
        $raw = trim((string) $raw);
        if ($raw === '' || Phone::digits($raw) === '') {
            return null;
        }
        $p = Phone::parse($raw, $countryCode ?: null, self::REGION);

        return $p['valid'] ? '+'.$p['wa_id'] : null;
    }

    /** Checks the keys and that the ExoPhone is in this Exotel account, then saves the line. */
    public function connect(array $input, User $user): PhoneLine
    {
        $c = new ExotelClient(trim((string) $input['api_key']), trim((string) $input['api_token']), trim((string) $input['account_sid']), trim((string) ($input['subdomain'] ?? 'api.exotel.com')));
        ExotelClient::validate($c->apiKey, $c->apiToken, $c->accountSid, $c->subdomain);
        $number = self::e164($input['number']);
        if (! $number) {
            throw new WhatsAppException('Write the ExoPhone with its country code, like +918047112345.', null, 422);
        }
        $found = $this->exophone($c, (string) $input['number'], $number);
        if (! $found) {
            throw new WhatsAppException("The number $number is not an ExoPhone of this Exotel account.", null, 422);
        }
        if (($found['Capabilities']['Voice'] ?? $found['capabilities']['voice'] ?? true) === false) {
            throw new WhatsAppException("The number $number can't make or take calls.", null, 422);
        }
        if (PhoneLine::withoutGlobalScopes()->where('number', $number)->where('business_id', '!=', Tenant::idOrFail())->where('status', PhoneLine::CONNECTED)->exists()) {
            throw new WhatsAppException('This number is already connected to another workspace. Disconnect it there first.', null, 409);
        }
        $line = PhoneLine::firstOrNew(['number' => $number]);
        $token = $line->exists && $line->isExotel() && $line->secret('webhook_token') !== '' ? $line->secret('webhook_token') : Str::random(48);
        $line->fill([
            'provider' => PhoneLine::EXOTEL,
            'name' => mb_substr(trim((string) ($input['name'] ?? '')) ?: ($line->exists ? $line->name : (($found['FriendlyName'] ?? $found['friendly_name'] ?? '') ?: $number)), 0, 100),
            'credentials' => ['api_key' => $c->apiKey, 'api_token' => $c->apiToken, 'account_sid' => $c->accountSid, 'subdomain' => $c->subdomain,
                'exophone_sid' => (string) ($found['Sid'] ?? $found['sid'] ?? ''), 'webhook_token' => $token],
            // Exotel can't run voice bots or voice flows.
            'voice_bot_id' => null, 'bot_flow_id' => null,
            'record_calls' => (bool) ($input['record_calls'] ?? $line->record_calls),
            'settings' => $this->cleanSettings($input, $line->exists && $line->isExotel() ? (array) $line->settings : []),
            'status' => PhoneLine::CONNECTED, 'created_by' => $user->id,
        ])->save();

        return $line;
    }

    /** Disconnecting only forgets the keys here: the App Bazaar flow stays in the Exotel account until removed there. */
    public function disconnect(PhoneLine $line): void
    {
        $line->update(['status' => PhoneLine::DISCONNECTED, 'credentials' => null]);
    }

    /**
     * The ExoPhone's details: the v1 per-number lookup shared with the SMS channel (tried as typed and in the
     * 0…/+91… form). Only when that finds nothing, the v2_beta ExoPhones list (not on every account) as a fallback.
     */
    private function exophone(ExotelClient $c, string $raw, string $number): ?array
    {
        if ($found = $c->findExophone($raw)) {
            return $found[1];
        }
        $want = substr(Phone::digits($number), -10);
        $url = 'https://'.$c->subdomain.'/v2_beta/Accounts/'.rawurlencode($c->accountSid).'/IncomingPhoneNumbers';
        $query = ['PageSize' => 100];
        for ($page = 0; $page < 10 && $url; $page++) {
            $res = $this->send(fn () => Http::withBasicAuth($c->apiKey, $c->apiToken)->acceptJson()->timeout(20)->get($url, $query));
            if ($res->status() === 404) {
                return null;
            }
            if (! $res->successful()) {
                throw new WhatsAppException(ExotelClient::message($res), null, $res->status() >= 500 ? 502 : 422);
            }
            foreach ((array) $res->json('incoming_phone_numbers', []) as $n) {
                if (is_array($n) && substr(Phone::digits((string) ($n['phone_number'] ?? '')), -10) === $want) {
                    return $n;
                }
            }
            $next = (string) $res->json('next_page_uri', '');
            // Only follow Exotel's own address for the next page.
            $url = $next === '' ? null : (str_starts_with($next, '/') ? 'https://'.$c->subdomain.$next : (str_starts_with($next, 'https://'.$c->subdomain.'/') ? $next : null));
            $query = [];
        }

        return null;
    }

    /** forward_numbers, forward_user_ids and business_hours_only, merged over what the line had. */
    public function cleanSettings(array $input, array $current = []): array
    {
        $out = ['forward_numbers' => array_values((array) ($current['forward_numbers'] ?? [])), 'forward_user_ids' => array_values((array) ($current['forward_user_ids'] ?? [])),
            'business_hours_only' => (bool) ($current['business_hours_only'] ?? false)];
        if (array_key_exists('forward_numbers', $input)) {
            $out['forward_numbers'] = array_values(array_unique(array_filter(array_map(fn ($n) => self::e164(is_string($n) ? $n : ''), (array) $input['forward_numbers']))));
        }
        if (array_key_exists('forward_user_ids', $input)) {
            $out['forward_user_ids'] = array_values(array_unique(array_filter((array) $input['forward_user_ids'], 'is_string')));
        }
        if (array_key_exists('business_hours_only', $input)) {
            $out['business_hours_only'] = (bool) $input['business_hours_only'];
        }

        return $out;
    }

    /** Click-to-call: Exotel rings the teammate's own phone first, then the customer, showing the ExoPhone. */
    public function clickToCall(PhoneLine $line, User $user, string $to, ?Contact $contact): PhoneCall
    {
        $agent = self::e164($user->phone_number, $user->country_code);
        if (! $agent) {
            throw new WhatsAppException('Add your own phone number in your profile first: Exotel rings it, then connects you to the customer.', null, 422);
        }
        $call = PhoneCall::create(['phone_line_id' => $line->id, 'contact_id' => $contact?->id, 'user_id' => $user->id, 'direction' => 'outbound',
            'from_number' => $line->number, 'to_number' => $to, 'status' => 'calling']);
        try {
            $sid = (string) self::client($line)->post('/Calls/connect.json', [
                'From' => $agent, 'To' => $to, 'CallerId' => $line->number, 'CallType' => 'trans',
                // Exotel refuses RecordingChannels on a call that isn't recorded ("Bad or missing parameters").
                'Record' => $line->record_calls ? 'true' : 'false', ...($line->record_calls ? ['RecordingChannels' => 'dual'] : []),
                'StatusCallback' => self::url($line, 'status'), 'StatusCallbackContentType' => 'application/json',
                'StatusCallbackEvents' => ['terminal', 'answered'], 'CustomField' => $call->id,
            ])['Call']['Sid'] ?? '';
            // The status report can be faster than this answer, so only the id is written.
            PhoneCall::whereKey($call->id)->update(['external_id' => $sid !== '' ? mb_substr($sid, 0, 64) : null]);
        } catch (WhatsAppException $e) {
            $call->update(['status' => 'failed', 'ended_at' => now(), 'error' => mb_substr($e->getMessage(), 0, 500)]);
            throw $e;
        }

        return $call->refresh();
    }

    /**
     * The Passthru applet. Put in the flow before the Connect applet it logs the incoming call; put after it (or the
     * same address used twice) it brings the outcome: DialCallStatus, DialCallDuration and RecordingUrl.
     */
    public function passthru(PhoneLine $line, array $p): void
    {
        $sid = mb_substr(trim((string) ($p['CallSid'] ?? '')), 0, 64);
        if ($sid === '') {
            return;
        }
        $call = PhoneCall::where('phone_line_id', $line->id)->where('external_id', $sid)->first();
        $isNew = ! $call;
        if (! $call) {
            $from = self::e164((string) ($p['CallFrom'] ?? $p['From'] ?? ''));
            $contact = null;
            if ($from) {
                $contact = Contact::where('wa_id', Phone::digits($from))->first()
                    ?? app(ContactService::class)->findOrCreateInbound($line->business_id, Phone::digits($from), null)[0];
            }
            $call = PhoneCall::create(['phone_line_id' => $line->id, 'contact_id' => $contact?->id, 'direction' => 'inbound', 'external_id' => $sid,
                'from_number' => $from ?? 'unknown', 'to_number' => $line->number, 'status' => 'calling']);
        }
        $outcome = (string) ($p['DialCallStatus'] ?? '');
        $type = (string) ($p['CallType'] ?? '');
        if ($outcome !== '' || in_array($type, ['completed', 'client-hangup', 'incomplete', 'voicemail', 'call-attempt'], true)) {
            $status = match (true) {
                $outcome === 'completed' || ($outcome === '' && $type === 'completed') => 'completed',
                $outcome === 'busy' => 'busy',
                $outcome === 'failed' => 'failed',
                $type === 'voicemail' => 'voicemail',
                $type === 'call-attempt' => 'completed',
                default => 'no_answer', // no-answer, canceled, the caller hung up while ringing, nobody picked up
            };
            $this->finish($line, $call, $status, (int) ($p['DialCallDuration'] ?? 0), (string) ($p['RecordingUrl'] ?? ''));
        } elseif ($isNew) {
            $this->notifyIncoming($line, $call);
        }
    }

    /**
     * The Connect applet's dynamic URL: whose phones ring. Exotel takes the numbers in order. Nobody to ring (or out of
     * working hours) answers 404, and Exotel goes on as if nobody picked up.
     *
     * @return ?array the JSON for Exotel, or null when nobody should be rung
     */
    public function ringList(PhoneLine $line): ?array
    {
        if ($line->setting('business_hours_only')) {
            $hours = app(BusinessHoursService::class);
            if (! $hours->isWithinWorkingHours($hours->get($line->business_id))) {
                return null;
            }
        }
        $numbers = (array) $line->setting('forward_numbers', []);
        $ids = (array) $line->setting('forward_user_ids', []);
        if ($ids) {
            $active = BusinessUser::where('business_id', $line->business_id)->whereIn('user_id', $ids)->where('is_active', true)->whereNotNull('accepted_at')->pluck('user_id');
            foreach (User::whereIn('id', $active)->get(['id', 'phone_number', 'country_code']) as $u) {
                if ($n = self::e164($u->phone_number, $u->country_code)) {
                    $numbers[] = $n;
                }
            }
        }
        $numbers = array_slice(array_values(array_unique(array_filter($numbers, fn ($n) => is_string($n) && $n !== $line->number))), 0, self::MAX_RING);
        if (! $numbers) {
            return null;
        }

        return ['fetch_after_attempt' => false, 'destination' => ['numbers' => $numbers], 'record' => (bool) $line->record_calls,
            'recording_channels' => 'dual', 'max_ringing_duration' => 30, 'max_conversation_duration' => 3600];
    }

    /** The status callback of a click-to-call: "answered" and then "terminal". */
    public function status(PhoneLine $line, array $p): void
    {
        $custom = (string) ($p['CustomField'] ?? '');
        $sid = (string) ($p['CallSid'] ?? '');
        $q = PhoneCall::where('phone_line_id', $line->id);
        $call = (Str::isUuid($custom) ? (clone $q)->find($custom) : null) ?? ($sid !== '' ? $q->where('external_id', $sid)->first() : null);
        if (! $call) {
            return;
        }
        if ($sid !== '' && ! $call->external_id) {
            $call->update(['external_id' => mb_substr($sid, 0, 64)]);
        }
        $status = (string) ($p['Status'] ?? '');
        if (($p['EventType'] ?? '') === 'answered' || $status === 'in-progress') {
            PhoneCall::whereKey($call->id)->whereIn('status', ['calling'])->whereNull('ended_at')->update(['status' => 'in_progress', 'answered_at' => now()]);

            return;
        }
        $mapped = ['completed' => 'completed', 'busy' => 'busy', 'no-answer' => 'no_answer', 'failed' => 'failed', 'canceled' => 'failed'][$status] ?? null;
        if ($mapped) {
            $this->finish($line, $call, $mapped, (int) ($p['ConversationDuration'] ?? 0), (string) ($p['RecordingUrl'] ?? ''));
        }
    }

    /** Writes the end of a call once. */
    private function finish(PhoneLine $line, PhoneCall $call, string $status, int $seconds, string $recordingUrl): void
    {
        $seconds = min(max($seconds, 0), 86400);
        $patch = ['status' => $status, 'ended_at' => now(), 'duration_seconds' => $status === 'completed' ? $seconds : 0];
        if ($status === 'completed' && $seconds > 0 && ! $call->answered_at) {
            $patch['answered_at'] = now()->subSeconds($seconds);
        }
        if ($recordingUrl !== '' && self::recordingHostAllowed($recordingUrl) && $call->recording_status !== 'deleted') {
            $patch += ['recording_status' => 'completed', 'recording_sid' => mb_substr((string) ($call->external_id ?: $call->id), 0, 64), 'recording_url' => $recordingUrl,
                'recording_seconds' => $seconds ?: null];
        }
        PhoneCall::whereKey($call->id)->whereNull('ended_at')->update(array_diff_key($patch, ['recording_url' => 1]));
        if (isset($patch['recording_url'])) {
            // Encrypted by the model cast; a late report with the recording still fills it in.
            $call->refresh()->forceFill(['recording_url' => $patch['recording_url'], 'recording_status' => 'completed', 'recording_sid' => $patch['recording_sid'],
                'recording_seconds' => $call->recording_seconds ?? $patch['recording_seconds']])->save();
        }
    }

    /** Recordings live at Exotel or in its storage at Amazon S3; any other address is never fetched. */
    public static function recordingHostAllowed(string $url): bool
    {
        $parts = parse_url($url);
        $host = strtolower((string) ($parts['host'] ?? ''));

        return ($parts['scheme'] ?? '') === 'https' && $host !== ''
            && (bool) preg_match('/(^|\.)(exotel\.com|exotel\.in|amazonaws\.com)$/', $host);
    }

    /** The recording passed on from Exotel. Exotel's own addresses get the line's keys; S3 addresses are signed already. */
    public function recording(PhoneCall $call, bool $download): StreamedResponse
    {
        $line = $call->line;
        $url = (string) $call->recording_url;
        if ($url === '' || ! self::recordingHostAllowed($url)) {
            throw new WhatsAppException('This call has no recording.', null, 404);
        }
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $http = Http::withOptions(['stream' => true])->timeout(60);
        if (preg_match('/(^|\.)exotel\.(com|in)$/', $host)) {
            if (! $line || $line->secret('api_key') === '') {
                throw new WhatsAppException('Connect the phone number again to play this recording.', null, 409);
            }
            $http = $http->withBasicAuth($line->secret('api_key'), $line->secret('api_token'));
        }
        $res = $this->send(fn () => $http->get($url));
        if (in_array($res->status(), [403, 404, 410], true)) {
            throw new WhatsAppException('The recording is no longer available at Exotel.', null, 404);
        }
        if (! $res->successful()) {
            throw new WhatsAppException('Exotel did not send the recording. Try again in a moment.', null, 502);
        }
        $type = str_contains((string) $res->header('Content-Type'), 'wav') ? ['audio/wav', 'wav'] : ['audio/mpeg', 'mp3'];
        $body = $res->toPsrResponse()->getBody();
        $headers = ['Content-Type' => $type[0], 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => ($download ? 'attachment' : 'inline').'; filename="call-'.$call->created_at?->format('Y-m-d-His').'.'.$type[1].'"'];
        if ($length = $res->header('Content-Length')) {
            $headers['Content-Length'] = $length;
        }

        return new StreamedResponse(function () use ($body) {
            while (! $body->eof()) {
                echo $body->read(65536);
                flush();
            }
        }, 200, $headers);
    }

    /** Exotel has no API to delete a recording: it is forgotten here and stays in the Exotel account. */
    public function forgetRecording(PhoneCall $call): void
    {
        $call->forceFill(['recording_status' => 'deleted', 'recording_sid' => null, 'recording_url' => null, 'recording_seconds' => null])->save();
    }

    public function format(PhoneLine $l, bool $admin): array
    {
        $out = ['settings' => ['forward_numbers' => array_values((array) $l->setting('forward_numbers', [])), 'forward_user_ids' => array_values((array) $l->setting('forward_user_ids', [])),
            'business_hours_only' => (bool) $l->setting('business_hours_only', false)]];
        if ($admin && $l->secret('webhook_token') !== '') {
            $out['exotel'] = ['account_sid' => $l->secret('account_sid'), 'subdomain' => $l->secret('subdomain'),
                'passthru_url' => self::url($l, 'passthru'), 'connect_url' => self::url($l, 'connect')];
        }

        return $out;
    }

    private function notifyIncoming(PhoneLine $line, PhoneCall $call): void
    {
        try {
            $ids = (array) $line->setting('forward_user_ids', []);
            $targets = $ids ? BusinessUser::where('business_id', $line->business_id)->whereIn('user_id', $ids)->where('is_active', true)->pluck('user_id')->all() : '*';
            $who = $call->contact?->name ?: $call->from_number;
            app(NotificationService::class)->notify($line->business_id, $targets ?: '*', 'call', 'Incoming phone call', $who.' is calling '.$line->name,
                ['phone_call_id' => $call->id, 'link' => '/calling/phone']);
        } catch (\Throwable $e) {
            Log::warning('Incoming Exotel call notification failed', ['phone_call_id' => $call->id, 'error' => $e->getMessage()]);
        }
    }

    /** @param  callable(): Response  $request */
    private function send(callable $request): Response
    {
        try {
            return $request();
        } catch (ConnectionException) {
            throw new WhatsAppException('Exotel could not be reached. Try again in a moment.', null, 502);
        }
    }
}
