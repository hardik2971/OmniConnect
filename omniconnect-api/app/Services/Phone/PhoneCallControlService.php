<?php

namespace App\Services\Phone;

use App\Exceptions\WhatsAppException;
use App\Models\PhoneCall;
use App\Models\PhoneLine;
use App\Services\Subscriptions\EntitlementService;
use App\Support\Tenant;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * What people do with calls from here: listen to and delete recordings, end a call that is going on,
 * and count the minutes. Twilio addresses and keys never leave the server.
 */
class PhoneCallControlService
{
    private const API = 'https://api.twilio.com/2010-04-01/Accounts/';

    /** Calls still "going on" after this long lost their last report from Twilio and are not shown as live. */
    public const LIVE_HOURS = 3;

    /**
     * The recording as an MP3, fetched from Twilio with the number's own keys and passed on as it arrives.
     * $voicemail: the voicemail left in a voice flow instead of the recording of the whole call.
     */
    public function recording(PhoneCall $call, bool $download, bool $voicemail = false): StreamedResponse
    {
        if (! $voicemail && $call->line?->isExotel()) {
            if (! $call->hasRecording()) {
                throw new WhatsAppException('This call has no recording.', null, 404);
            }

            return app(ExotelLineService::class)->recording($call, $download);
        }
        $line = $this->lineWithKeys($call, 'play', $voicemail);
        $sid = $voicemail ? $call->voicemail_sid : $call->recording_sid;
        $res = $this->send(fn (PendingRequest $h) => $h->withOptions(['stream' => true])->timeout(60)
            ->get(self::API.$line->secret('account_sid').'/Recordings/'.$sid.'.mp3'), $line);
        if ($res->status() === 404) {
            $call->update($voicemail ? ['voicemail_status' => 'deleted', 'voicemail_sid' => null] : ['recording_status' => 'deleted', 'recording_sid' => null]);
            throw new WhatsAppException('The recording is no longer in your Twilio account.', null, 404);
        }
        if (! $res->successful()) {
            throw new WhatsAppException('Twilio did not send the recording. Try again in a moment.', null, 502);
        }
        $body = $res->toPsrResponse()->getBody();
        $headers = ['Content-Type' => 'audio/mpeg', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => ($download ? 'attachment' : 'inline').'; filename="'.($voicemail ? 'voicemail-' : 'call-').$call->created_at?->format('Y-m-d-His').'.mp3"'];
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

    /** Deletes the recording (or the voicemail) at Twilio and here. */
    public function deleteRecording(PhoneCall $call, bool $voicemail = false): void
    {
        if (! $voicemail && $call->line?->isExotel()) {
            if (! $call->hasRecording()) {
                throw new WhatsAppException('This call has no recording.', null, 404);
            }
            app(ExotelLineService::class)->forgetRecording($call);

            return;
        }
        $line = $this->lineWithKeys($call, 'delete', $voicemail);
        $sid = $voicemail ? $call->voicemail_sid : $call->recording_sid;
        $res = $this->send(fn (PendingRequest $h) => $h->timeout(20)->delete(self::API.$line->secret('account_sid').'/Recordings/'.$sid.'.json'), $line);
        // 404: somebody already deleted it in the Twilio console.
        if (! $res->successful() && $res->status() !== 404) {
            throw new WhatsAppException('Twilio: '.($res->json('message') ?: 'the recording could not be deleted.'), null, 502);
        }
        $call->update($voicemail ? ['voicemail_status' => 'deleted', 'voicemail_sid' => null, 'voicemail_seconds' => null]
            : ['recording_status' => 'deleted', 'recording_sid' => null, 'recording_seconds' => null]);
    }

    /** Hangs up a call that is going on. Twilio then reports the end as usual. */
    public function end(PhoneCall $call): void
    {
        if ($call->line?->isExotel()) {
            throw new WhatsAppException('Exotel calls can\'t be ended from here: hang up on the phone.', null, 422);
        }
        if (! $call->isOpen()) {
            throw new WhatsAppException('This call has already ended.', null, 409);
        }
        if (! $call->external_id) {
            throw new WhatsAppException('The call is still being placed. Try again in a few seconds.', null, 409);
        }
        $line = $call->line;
        if (! $line || $line->status !== PhoneLine::CONNECTED) {
            throw new WhatsAppException('The phone number of this call is not connected any more.', null, 409);
        }
        $res = $this->send(fn (PendingRequest $h) => $h->asForm()->acceptJson()->timeout(20)
            ->post(self::API.$line->secret('account_sid').'/Calls/'.$call->external_id.'.json', ['Status' => 'completed']), $line);
        if (! $res->successful()) {
            // Twilio refuses when the call is already over; its own report will follow.
            throw new WhatsAppException('Twilio: '.($res->json('message') ?: 'the call could not be ended.'), null, $res->status() === 404 ? 409 : 502);
        }
        $call->update(['end_reason' => 'ended_here']);
    }

    /**
     * Call minutes this month, counted like Twilio bills them: every call rounded up to the full minute.
     * A colleague's leg of a transferred call is billed by Twilio on top and is not in here.
     *
     * `limit` is the plan's minutes a month (null = unlimited) and `remaining` what is left of it (null = unlimited);
     * the plan check (EntitlementService) counts with the same PhoneCall::monthUsage().
     *
     * @return array{month: string, minutes: int, inbound_minutes: int, outbound_minutes: int, calls: int, limit: ?int, remaining: ?int, lines: list<array>}
     */
    public function usage(): array
    {
        $businessId = Tenant::idOrFail();
        $totals = ['minutes' => 0, 'inbound_minutes' => 0, 'outbound_minutes' => 0, 'calls' => 0];
        $lines = [];
        foreach (PhoneCall::monthUsage($businessId) as $row) {
            $way = $row->direction === 'inbound' ? 'inbound_minutes' : 'outbound_minutes';
            $totals['minutes'] += $row->minutes;
            $totals[$way] += $row->minutes;
            $totals['calls'] += $row->calls;
            $key = (string) $row->phone_line_id;
            $lines[$key] ??= ['inbound_minutes' => 0, 'outbound_minutes' => 0, 'minutes' => 0, 'calls' => 0];
            $lines[$key]['minutes'] += $row->minutes;
            $lines[$key][$way] += $row->minutes;
            $lines[$key]['calls'] += $row->calls;
        }
        $known = PhoneLine::whereIn('id', array_filter(array_keys($lines)))->get(['id', 'name', 'number'])->keyBy('id');
        $limit = app(EntitlementService::class)->limitFor($businessId, 'voice_minutes_per_month');

        return ['month' => now()->format('Y-m'), ...$totals,
            'limit' => $limit,
            'remaining' => $limit === null ? null : max(0, $limit - $totals['minutes']),
            'lines' => collect($lines)->map(fn ($v, $id) => ['id' => $id ?: null, 'name' => $known[$id]->name ?? null, 'number' => $known[$id]->number ?? null] + $v)
                ->sortByDesc('minutes')->values()->all()];
    }

    private function lineWithKeys(PhoneCall $call, string $doing, bool $voicemail = false): PhoneLine
    {
        if (! ($voicemail ? $call->hasVoicemail() : $call->hasRecording())) {
            throw new WhatsAppException($voicemail ? 'This call has no voicemail.' : 'This call has no recording.', null, 404);
        }
        $line = $call->line;
        if (! $line || $line->secret('account_sid') === '') {
            throw new WhatsAppException($doing === 'delete'
                ? 'Connect the phone number again to delete this recording in your Twilio account.'
                : 'Connect the phone number again to play this recording.', null, 409);
        }

        return $line;
    }

    /** @param  callable(PendingRequest): Response  $request */
    private function send(callable $request, PhoneLine $line): Response
    {
        try {
            return $request(Http::withBasicAuth($line->secret('account_sid'), $line->secret('auth_token')));
        } catch (ConnectionException) {
            throw new WhatsAppException('Twilio could not be reached. Try again in a moment.', null, 502);
        }
    }
}
