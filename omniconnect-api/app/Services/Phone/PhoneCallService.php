<?php

namespace App\Services\Phone;

use App\Models\Contact;
use App\Models\PhoneCall;
use App\Models\PhoneLine;
use App\Models\VoiceBot;
use App\Services\AI\AiAgentService;
use App\Support\ContactText;
use App\Support\Phone;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Holds the conversation. Twilio asks what to do after every step and gets a small XML answer:
 * speak, listen, connect with a person or hang up.
 */
class PhoneCallService
{
    private const MAX_SILENCES = 2;

    public function __construct(private PhoneAgent $agent, private VoiceCampaignService $campaigns, private VoiceFlowRunner $flows) {}

    /** Somebody calls the number. */
    public function incoming(PhoneLine $line, array $p): string
    {
        $from = (string) ($p['From'] ?? '');
        $digits = Phone::digits($from);
        $contact = strlen($digits) >= 8 ? Contact::where('wa_id', $digits)->first() : null;
        if ($contact?->is_blocked) {
            return self::xml('<Reject/>');
        }
        // A line linked to a live voice flow is answered by the flow; every other line as before.
        $flow = $line->bot_flow_id ? $line->flow : null;
        if ($flow?->is_active && $flow->isVoice()) {
            $call = PhoneCall::firstOrCreate(['external_id' => (string) ($p['CallSid'] ?? '')], [
                'phone_line_id' => $line->id, 'bot_flow_id' => $flow->id, 'contact_id' => $contact?->id, 'direction' => 'inbound',
                'from_number' => mb_substr($from !== '' ? $from : 'unknown', 0, 24), 'to_number' => $line->number, 'status' => 'in_progress', 'answered_at' => now(),
            ]);

            return $this->flows->start($line, $call, $flow, $this->record($line, $call));
        }
        $bot = $line->bot;
        // Twilio can ask twice about the same call.
        $call = PhoneCall::firstOrCreate(['external_id' => (string) ($p['CallSid'] ?? '')], [
            'phone_line_id' => $line->id, 'voice_bot_id' => $bot?->id, 'contact_id' => $contact?->id, 'direction' => 'inbound',
            'from_number' => mb_substr($from !== '' ? $from : 'unknown', 0, 24), 'to_number' => $line->number, 'status' => 'in_progress', 'answered_at' => now(),
        ]);
        if (! $bot?->is_active) {
            $language = $bot?->language ?? 'en-US';

            return self::xml(self::say($bot, Voices::phrase($language, 'closed')).'<Hangup/>');
        }

        return $this->open($line, $call, $bot->greeting);
    }

    /** Somebody picks up a call we made. */
    public function start(PhoneLine $line, PhoneCall $call, array $p): string
    {
        if (! $call->isOpen() || ! $call->bot) {
            return self::xml('<Hangup/>');
        }
        $campaign = $call->campaign;
        $by = (string) ($p['AnsweredBy'] ?? '');
        if (str_starts_with($by, 'machine') || $by === 'fax') {
            $text = $by === 'fax' ? '' : $this->words((string) $campaign?->voicemail_text, $call);
            $call->update(['status' => 'voicemail', 'answered_at' => now()]);
            if ($text !== '') {
                $this->write($call, 'bot', $text);
            }

            return self::xml(($text !== '' ? self::say($call->bot, $text) : '').'<Hangup/>');
        }
        $call->update(['status' => 'in_progress', 'answered_at' => $call->answered_at ?? now()]);

        return $this->open($line, $call, $campaign?->opening ?: $call->bot->greeting);
    }

    /** A voice flow hands the call to a voice bot: it greets the caller and holds the rest of the call. Returns TwiML without <Response>. */
    public function handOver(PhoneLine $line, PhoneCall $call, VoiceBot $bot): string
    {
        $call->update(['voice_bot_id' => $bot->id, 'silences' => 0]);
        $call->setRelation('bot', $bot);
        $text = $this->words($bot->greeting, $call);
        $this->write($call, 'bot', $text);

        return self::inner($this->listen($line, $call, $text));
    }

    /** The TwiML inside <Response>. */
    private static function inner(string $xml): string
    {
        return (string) preg_replace(['#^<\?xml[^>]*\?><Response>#', '#</Response>$#'], '', $xml);
    }

    private function open(PhoneLine $line, PhoneCall $call, string $greeting): string
    {
        $text = $this->words($greeting, $call);
        if (! $call->turns()->exists()) {
            $this->write($call, 'bot', $text);
        }

        return $this->listen($line, $call, $text, $this->record($line, $call));
    }

    /** Starts recording the whole call in the background when the number records calls. */
    private function record(PhoneLine $line, PhoneCall $call): string
    {
        // Twilio can ask twice about the same call: only the first answer starts a recording.
        if (! $line->record_calls || ! PhoneCall::whereKey($call->id)->whereNull('recording_status')->update(['recording_status' => 'recording'])) {
            return '';
        }

        return '<Start><Recording channels="dual" recordingStatusCallbackMethod="POST" recordingStatusCallbackEvent="completed absent" recordingStatusCallback="'
            .self::e(PhoneLineService::url($line, "calls/{$call->id}/recording")).'"/></Start>';
    }

    /** Twilio's report about the recording of a call. */
    public function recorded(PhoneCall $call, array $p): void
    {
        if ($call->recording_status === 'deleted') {
            return;
        }
        $patch = match ((string) ($p['RecordingStatus'] ?? '')) {
            'completed' => ['recording_status' => 'completed', 'recording_sid' => mb_substr((string) ($p['RecordingSid'] ?? ''), 0, 64) ?: null,
                'recording_seconds' => min(max((int) ($p['RecordingDuration'] ?? 0), 0), 86400)],
            'absent' => ['recording_status' => 'absent', 'recording_sid' => null],
            'failed' => ['recording_status' => 'failed', 'recording_sid' => null],
            default => null,
        };
        if ($patch) {
            $call->update($patch);
        }
    }

    /** The person said something, pressed a key or stayed silent. */
    public function turn(PhoneLine $line, PhoneCall $call, array $p): string
    {
        $lock = Cache::lock('phone-turn:'.$call->id, 20);
        if (! $lock->get()) {
            return self::xml('<Pause length="5"/><Redirect method="POST">'.self::e(PhoneLineService::url($line, "calls/{$call->id}/turn")).'</Redirect>');
        }
        try {
            return $this->next($line, $call->refresh(), $p);
        } finally {
            $lock->release();
        }
    }

    private function next(PhoneLine $line, PhoneCall $call, array $p): string
    {
        $bot = $call->bot;
        if (! $call->isOpen() || ! $bot) {
            return self::xml('<Hangup/>');
        }
        $heard = mb_substr(trim((string) ($p['SpeechResult'] ?? '')), 0, 1000);
        if ((string) ($p['Digits'] ?? '') === '0') {
            return $this->transfer($line, $call);
        }
        if ($heard === '') {
            $call->increment('silences');

            return $call->silences >= self::MAX_SILENCES
                ? $this->close($call, Voices::phrase($bot->language, 'goodbye'), 'silence')
                : $this->listen($line, $call, Voices::phrase($bot->language, 'silence'));
        }
        $this->write($call, 'caller', $heard);
        $call->update(['silences' => 0]);

        if ($call->answered_at && $call->answered_at->lt(now()->subMinutes($bot->max_minutes))) {
            return $this->close($call, Voices::phrase($bot->language, 'goodbye'), 'time_limit');
        }
        if (AiAgentService::isHumanHandoffRequest($heard) && $bot->transfer_number) {
            return $this->transfer($line, $call);
        }
        if (! $this->agent->isAllowed($call->business_id)) {
            return $this->giveUp($line, $call);
        }
        try {
            $answer = $this->agent->answer($call, $heard);
        } catch (\Throwable $e) {
            Log::warning('[Phone] no answer from the AI service', ['phone_call_id' => $call->id, 'error' => $e->getMessage()]);
            $failures = (int) Cache::increment('phone-trouble:'.$call->id);
            Cache::put('phone-trouble:'.$call->id, $failures, 3600);

            return $failures >= 2 ? $this->giveUp($line, $call) : $this->listen($line, $call, Voices::phrase($bot->language, 'again'));
        }
        if ($answer['action'] === 'stop') {
            $call->contact?->update(['allow_campaign' => false]);

            return $this->close($call, Voices::phrase($bot->language, 'opted_out'), 'opted_out');
        }
        $text = $answer['text'] !== '' ? $answer['text'] : Voices::phrase($bot->language, $answer['action'] === 'end' ? 'goodbye' : 'again');
        if ($answer['action'] === 'transfer') {
            return $this->transfer($line, $call, $bot->transfer_number ? $answer['text'] : '');
        }
        $this->write($call, 'bot', $text, true);
        if ($answer['action'] === 'end') {
            $call->update(['end_reason' => 'goodbye']);

            return self::xml(self::say($bot, $text).'<Hangup/>');
        }

        return $this->listen($line, $call, $text);
    }

    private function transfer(PhoneLine $line, PhoneCall $call, string $text = ''): string
    {
        $bot = $call->bot;
        if (! $bot->transfer_number) {
            $text = Voices::phrase($bot->language, 'no_person');
            $this->write($call, 'bot', $text);

            return $this->listen($line, $call, $text);
        }
        $isAi = $text !== '';
        $text = $text !== '' ? $text : Voices::phrase($bot->language, 'transfer');
        $this->write($call, 'bot', $text, $isAi);
        $call->update(['end_reason' => 'transferred']);

        return self::xml(self::say($bot, $text).'<Dial timeout="25" callerId="'.self::e($line->number).'" method="POST" action="'
            .self::e(PhoneLineService::url($line, "calls/{$call->id}/transferred")).'"><Number>'.self::e($bot->transfer_number).'</Number></Dial>');
    }

    /** After the colleague's part of the call. */
    public function transferred(PhoneCall $call, array $p): string
    {
        if (($p['DialCallStatus'] ?? '') === 'completed' || ! $call->bot) {
            return self::xml('<Hangup/>');
        }

        return $this->close($call, Voices::phrase($call->bot->language, 'transfer_missed'), 'transfer_missed');
    }

    /** The assistant can't go on: a person takes over if there is one. */
    private function giveUp(PhoneLine $line, PhoneCall $call): string
    {
        return $call->bot->transfer_number ? $this->transfer($line, $call) : $this->close($call, Voices::phrase($call->bot->language, 'trouble'), 'trouble');
    }

    private function close(PhoneCall $call, string $text, string $reason): string
    {
        $this->write($call, 'bot', $text);
        $call->update(['end_reason' => $reason]);

        return self::xml(self::say($call->bot, $text).'<Hangup/>');
    }

    /** Twilio's report when the call is over. */
    public function finished(PhoneCall $call, array $p): void
    {
        $status = ['completed' => 'completed', 'busy' => 'busy', 'no-answer' => 'no_answer', 'failed' => 'failed', 'canceled' => 'failed'][$p['CallStatus'] ?? ''] ?? null;
        if (! $status || $call->ended_at) {
            return;
        }
        if ($status === 'completed' && $call->status === 'voicemail') {
            $status = 'voicemail';
        }
        $won = PhoneCall::whereKey($call->id)->whereNull('ended_at')->update(['status' => $status, 'ended_at' => now(), 'duration_seconds' => min((int) ($p['CallDuration'] ?? 0), 86400),
            'external_id' => $call->external_id ?? ($p['CallSid'] ?? null)]);
        if ($won && $call->voice_campaign_contact_id) {
            $this->campaigns->called($call->refresh());
        }
    }

    private function words(string $text, PhoneCall $call): string
    {
        $text = ContactText::fill(ContactText::vary($text, $call->contact_id ?? $call->id), $call->contact ?? new Contact);

        return trim((string) preg_replace(['/\s+/u', '/\s+([,.!?])/u'], [' ', '$1'], $text));
    }

    private function write(PhoneCall $call, string $speaker, string $text, bool $isAi = false): void
    {
        $call->turns()->create(['position' => (int) $call->turns()->reorder()->max('position') + 1, 'speaker' => $speaker, 'text' => $text, 'is_ai' => $isAi]);
    }

    private function listen(PhoneLine $line, PhoneCall $call, string $text, string $before = ''): string
    {
        $bot = $call->bot;

        return self::xml($before.'<Gather input="dtmf speech" numDigits="1" timeout="6" speechTimeout="auto" actionOnEmptyResult="true" language="'.self::e($bot->language)
            .'" method="POST" action="'.self::e(PhoneLineService::url($line, "calls/{$call->id}/turn")).'">'.self::say($bot, $text).'</Gather>');
    }

    private static function say(?VoiceBot $bot, string $text): string
    {
        return '<Say voice="'.self::e($bot?->voice ?? 'Polly.Joanna-Neural').'" language="'.self::e($bot?->language ?? 'en-US').'">'.self::e($text).'</Say>';
    }

    private static function e(string $v): string
    {
        return htmlspecialchars($v, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    public static function xml(string $inner): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?><Response>'.$inner.'</Response>';
    }
}
