<?php

namespace App\Services\Phone;

use App\Exceptions\WhatsAppException;
use App\Models\PhoneCall;
use App\Models\PhoneLine;
use App\Models\User;
use App\Models\VoiceCampaign;
use App\Services\Channels\SmsDriver;
use App\Support\Phone;
use App\Support\Tenant;
use Illuminate\Support\Facades\Log;

/** Connects Twilio numbers and starts calls from them. */
class PhoneLineService
{
    public function __construct(private SmsDriver $twilio) {}

    public static function url(PhoneLine $line, string $path): string
    {
        return rtrim((string) config('app.url'), '/').'/api/v1/webhooks/phone/'.$line->id.'/'.$path;
    }

    public function connect(array $input, User $user): PhoneLine
    {
        $sid = trim((string) $input['account_sid']);
        $token = trim((string) $input['auth_token']);
        $number = '+'.Phone::digits($input['number']);
        $found = $this->twilio->api($sid, $token, 'get', '/IncomingPhoneNumbers.json', ['PhoneNumber' => $number])->json('incoming_phone_numbers.0');
        if (! $found) {
            throw new WhatsAppException("The number $number is not in this Twilio account.", null, 422);
        }
        if (! ($found['capabilities']['voice'] ?? false)) {
            throw new WhatsAppException("The number $number can't make or take calls.", null, 422);
        }
        if (PhoneLine::withoutGlobalScopes()->where('number', $number)->where('business_id', '!=', Tenant::idOrFail())->where('status', PhoneLine::CONNECTED)->exists()) {
            throw new WhatsAppException('This number is already connected to another workspace. Disconnect it there first.', null, 409);
        }
        $line = PhoneLine::firstOrNew(['number' => $number]);
        $ours = str_contains((string) ($found['voice_url'] ?? ''), '/webhooks/phone/');
        $line->fill([
            'provider' => PhoneLine::TWILIO,
            'name' => mb_substr(trim((string) ($input['name'] ?? '')) ?: ($line->exists ? $line->name : (($found['friendly_name'] ?? '') ?: $number)), 0, 100),
            'credentials' => ['account_sid' => $sid, 'auth_token' => $token, 'number_sid' => $found['sid'],
                // Put back when the number is disconnected here.
                'old_voice_url' => $ours ? $line->secret('old_voice_url') : (string) ($found['voice_url'] ?? ''),
                'old_status_url' => $ours ? $line->secret('old_status_url') : (string) ($found['status_callback'] ?? '')],
            'voice_bot_id' => array_key_exists('voice_bot_id', $input) ? $input['voice_bot_id'] : $line->voice_bot_id,
            'bot_flow_id' => ! empty($input['voice_bot_id']) ? null : $line->bot_flow_id,
            'record_calls' => (bool) ($input['record_calls'] ?? $line->record_calls),
            'status' => PhoneLine::DISCONNECTED, 'created_by' => $user->id,
        ])->save();
        $this->number($line, ['VoiceUrl' => self::url($line, 'answer'), 'VoiceMethod' => 'POST', 'StatusCallback' => self::url($line, 'status'), 'StatusCallbackMethod' => 'POST']);
        $line->update(['status' => PhoneLine::CONNECTED]);

        return $line;
    }

    public function disconnect(PhoneLine $line): void
    {
        try {
            $this->number($line, ['VoiceUrl' => $line->secret('old_voice_url'), 'StatusCallback' => $line->secret('old_status_url')]);
        } catch (\Throwable $e) {
            // The account may be closed or its password changed; it must still be possible to remove it here.
            Log::info('Twilio could not be told about the disconnect', ['phone_line_id' => $line->id, 'error' => $e->getMessage()]);
        }
        $line->update(['status' => PhoneLine::DISCONNECTED, 'credentials' => null]);
        VoiceCampaign::where('phone_line_id', $line->id)->whereIn('status', ['running', 'scheduled'])
            ->update(['status' => 'paused', 'last_error' => 'The phone number was disconnected.']);
    }

    /** Starts an outgoing call. The call is marked as failed when Twilio refuses it. */
    public function dial(PhoneLine $line, PhoneCall $call, int $maxMinutes, bool $detectMachine, bool $waitForBeep = false): void
    {
        try {
            if ($line->status !== PhoneLine::CONNECTED) {
                throw new WhatsAppException('The phone number is not connected.', null, 409);
            }
            if ($line->isExotel()) {
                throw new WhatsAppException(PhoneLine::EXOTEL_ONLY_CALLS, null, 422);
            }
            $sid = $this->twilio->api($line->secret('account_sid'), $line->secret('auth_token'), 'post', '/Calls.json', array_filter([
                'To' => $call->to_number, 'From' => $line->number, 'Url' => self::url($line, "calls/{$call->id}/start"), 'Method' => 'POST',
                'StatusCallback' => self::url($line, "calls/{$call->id}/status"), 'StatusCallbackMethod' => 'POST',
                'Timeout' => 25, 'TimeLimit' => ($maxMinutes + 1) * 60,
                'MachineDetection' => $detectMachine ? ($waitForBeep ? 'DetectMessageEnd' : 'Enable') : null,
            ]))->json('sid');
            // The status report can be faster than this answer, so only the id is written.
            PhoneCall::whereKey($call->id)->update(['external_id' => $sid]);
        } catch (WhatsAppException $e) {
            $call->update(['status' => 'failed', 'ended_at' => now(), 'error' => mb_substr($e->getMessage(), 0, 500)]);
            throw $e;
        }
    }

    private function number(PhoneLine $line, array $fields): void
    {
        $this->twilio->api($line->secret('account_sid'), $line->secret('auth_token'), 'post', '/IncomingPhoneNumbers/'.$line->secret('number_sid').'.json', $fields);
    }

    public function format(PhoneLine $l): array
    {
        return ['id' => $l->id, 'number' => $l->number, 'name' => $l->name, 'provider' => (string) ($l->provider ?: PhoneLine::TWILIO), 'voice_bot_id' => $l->voice_bot_id, 'voice_bot_name' => $l->bot?->name,
            'bot_flow_id' => $l->bot_flow_id, 'bot_flow_name' => $l->bot_flow_id ? $l->flow?->name : null,
            'is_answering' => $l->bot_flow_id ? (bool) $l->flow?->is_active : (bool) $l->bot?->is_active,
            'record_calls' => (bool) $l->record_calls, 'created_at' => $l->created_at?->toIso8601String()];
    }
}
