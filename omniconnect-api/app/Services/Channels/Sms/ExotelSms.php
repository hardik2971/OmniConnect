<?php

namespace App\Services\Channels\Sms;

use App\Exceptions\WhatsAppException;
use App\Models\ChannelConnection;
use App\Models\Message;
use App\Services\Exotel\ExotelClient;
use App\Support\Phone;
use Illuminate\Support\Str;

/**
 * An ExoPhone (or DLT sender ID) at Exotel, with the workspace's own API key and token.
 *
 * Exotel has no API to point an ExoPhone's incoming SMS at us, and doesn't sign its requests: the owner pastes our
 * address, which holds an unguessable token, into an SMS app (Passthru) in the Exotel dashboard. Delivery reports
 * come to the same address as each message's StatusCallback.
 *
 * India (DLT): every SMS needs the entity ID and the text must match an approved template. The connection keeps the
 * entity ID, an optional sender ID (header) and a default template ID; a message may carry its own template ID in
 * payload.sms.dlt_template_id.
 */
class ExotelSms implements SmsProvider
{
    /** Campaign messages per second: Exotel takes 200 API requests a minute per account (3.3 a second). */
    public const CAMPAIGN_RATE = 3;

    /** Seconds to wait before trying a send again when Exotel says too many requests (200 a minute per account). */
    public static int $retryWait = 2;

    public function check(array $input): array
    {
        $key = trim((string) ($input['api_key'] ?? ''));
        $token = trim((string) ($input['api_token'] ?? ''));
        $sid = trim((string) ($input['account_sid'] ?? ''));
        $subdomain = strtolower(trim((string) (($input['subdomain'] ?? '') ?: 'api.exotel.com')));
        ExotelClient::validate($key, $token, $sid, $subdomain);
        $settings = self::settings($input);
        $client = new ExotelClient($key, $token, $sid, $subdomain);
        [$exophone, $found] = $this->findNumber($client, (string) ($input['phone_number'] ?? ''));
        $caps = (array) ($found['Capabilities'] ?? $found['capabilities'] ?? []);
        $sms = $caps['Sms'] ?? $caps['sms'] ?? $caps['SMS'] ?? null;
        if ($sms === false || $sms === 'false') {
            throw new WhatsAppException("The ExoPhone $exophone can't send SMS. Ask Exotel to enable SMS on it.", null, 422);
        }
        $number = self::international((string) (($found['PhoneNumber'] ?? $found['phone_number'] ?? '') ?: $exophone));

        return [
            'external_id' => $number, 'name' => (string) (($found['FriendlyName'] ?? $found['friendly_name'] ?? '') ?: $number),
            'credentials' => [
                'provider' => 'exotel', 'api_key' => $key, 'api_token' => $token, 'account_sid' => $sid, 'subdomain' => $subdomain,
                'exophone' => $exophone,
                // Kept when the keys are replaced, so the address pasted in the Exotel dashboard keeps working.
                'webhook_token' => (string) (($input['webhook_token'] ?? '') ?: Str::random(48)),
            ],
            'details' => ['phone_number' => $number, 'provider' => 'exotel'] + $settings,
        ];
    }

    /** DLT entity ID, default template ID and sender ID, checked; empty ones are left out. */
    public static function settings(array $input): array
    {
        $out = [];
        foreach (['dlt_entity_id' => 'DLT entity ID', 'dlt_template_id' => 'DLT template ID'] as $field => $label) {
            $v = preg_replace('/\s+/', '', (string) ($input[$field] ?? ''));
            if ($v !== '' && ! preg_match('/^\d{6,30}$/', $v)) {
                throw new WhatsAppException("The $label is a number of digits, as shown on your DLT portal.", null, 422);
            }
            $out[$field] = $v;
        }
        $sender = trim((string) ($input['sender_id'] ?? ''));
        if ($sender !== '' && ! preg_match('/^[A-Za-z0-9]{3,11}$/', $sender)) {
            throw new WhatsAppException('The sender ID is the approved header, 3 to 11 letters or digits (often 6 letters, like SHOPIN).', null, 422);
        }
        $out['sender_id'] = $sender === '' ? '' : strtoupper($sender);

        return array_filter($out, fn ($v) => $v !== '');
    }

    /**
     * Looks the ExoPhone up as typed, then in the other usual form (08047112345 or +918047112345).
     *
     * @return array{0: string, 1: array} [the number as Exotel knows it, its details]
     */
    private function findNumber(ExotelClient $client, string $raw): array
    {
        if (strlen(Phone::digits($raw)) < 6) {
            throw new WhatsAppException('Enter the ExoPhone: the number shown in ExoPhones in the Exotel dashboard.', null, 422);
        }

        // The same lookup as phone lines (ExotelClient::findExophone).
        return $client->findExophone($raw)
            ?? throw new WhatsAppException("The number $raw is not an ExoPhone of this Exotel account.", null, 422);
    }

    public function activate(ChannelConnection $c): void
    {
        // Nothing to register: the owner pastes webhookUrl() into the Exotel dashboard (see the connect dialog).
    }

    public function deactivate(ChannelConnection $c): void {}

    public function sendsPicture(string $to): bool
    {
        return false;
    }

    public function sendPart(ChannelConnection $c, string $to, string $body, ?string $picture, array $message): ?string
    {
        $details = $c->details ?? [];
        $record = $message['record'] ?? null;
        $template = ($record instanceof Message ? ($record->payload['sms']['dlt_template_id'] ?? null) : null)
            ?? ($message['dlt_template_id'] ?? null) ?? ($details['dlt_template_id'] ?? null);
        $fields = array_filter([
            'From' => ($details['sender_id'] ?? '') ?: ($c->secret('exophone') ?: $c->external_id),
            'To' => $to,
            'Body' => $body,
            'StatusCallback' => $this->webhookUrl($c),
            'DltEntityId' => $details['dlt_entity_id'] ?? null,
            'DltTemplateId' => $template,
            // Hindi and other scripts, emoji: sent as unicode, else they arrive as question marks.
            'EncodingType' => preg_match('/[^\x00-\x7F]/', $body) ? 'unicode' : null,
        ], fn ($v) => $v !== null && $v !== '');
        $client = ExotelClient::fromCredentials($c->credentials ?? []);
        for ($try = 0; ; $try++) {
            $res = $client->send('post', '/Sms/send.json', $fields);
            if ($res->status() !== 429 || $try >= 2) {
                break;
            }
            sleep(self::$retryWait);
        }
        if (! $res->successful()) {
            throw new WhatsAppException(ExotelClient::message($res), null, $res->status() >= 500 ? 502 : 422);
        }

        return $res->json('SMSMessage.Sid') ?? $res->json('SmsMessage.Sid');
    }

    public function events(ChannelConnection $c, array $p): array
    {
        $sid = (string) ($p['SmsSid'] ?? $p['Sid'] ?? '');
        if (isset($p['Status']) && $p['Status'] !== '') {
            return $sid === '' ? [] : array_filter([self::report($sid, $p)]);
        }
        $from = trim((string) ($p['From'] ?? ''));
        if ($from === '' || Phone::digits($from) === '') {
            return [];
        }
        $phone = self::international($from, $c->external_id);
        $id = $sid !== '' ? $sid : 'in-'.substr(hash('sha256', $from.'|'.($p['Date'] ?? '').'|'.($p['Body'] ?? '')), 0, 32);

        return [['kind' => 'message', 'id' => $id, 'from' => $phone, 'phone' => $phone, 'text' => isset($p['Body']) ? (string) $p['Body'] : null]];
    }

    /** A delivery report: sent (Exotel's word for reached the phone) or delivered, failed, failed-dnd. */
    private static function report(string $sid, array $p): ?array
    {
        $status = strtolower(str_replace('-', '_', (string) $p['Status']));
        $detail = strtoupper((string) ($p['DetailedStatus'] ?? ''));
        $code = (string) ($p['DetailedStatusCode'] ?? '');
        if (in_array($status, ['sent', 'delivered'], true) && ($detail === '' || str_starts_with($detail, 'DELIVERED'))) {
            return ['kind' => 'status', 'id' => $sid, 'status' => 'delivered', 'error' => null];
        }
        if (! str_starts_with($status, 'failed')) {
            return null; // queued, sending, submitted: not final yet
        }
        $why = match (true) {
            $status === 'failed_dnd' || str_contains($detail, 'DND') => 'the number is on the Do Not Disturb list, which blocks promotional SMS',
            str_contains($detail, 'TEMPLATE') || str_contains($detail, 'DLT') || str_contains($detail, 'HEADER') || str_contains($detail, 'ENTITY') => 'the text, sender ID or template doesn\'t match what is approved on the DLT portal',
            str_contains($detail, 'INVALID') => 'the number is not valid',
            str_contains($detail, 'SWITCHED_OFF') || str_contains($detail, 'ABSENT') || str_contains($detail, 'UNAVAILABLE') => 'the phone was switched off or out of reach',
            $detail !== '' => strtolower(str_replace('_', ' ', $detail)),
            default => null,
        };

        return ['kind' => 'status', 'id' => $sid, 'status' => 'failed',
            'error' => 'The SMS was not delivered'.($why ? ': '.$why : '').($code !== '' ? ' (Exotel code '.$code.').' : '.')];
    }

    /**
     * A number in +E.164. Exotel writes Indian numbers the national way (09876543210); an Indian ExoPhone reads a
     * bare 10-digit number as Indian too.
     */
    public static function international(string $raw, ?string $exophone = null): string
    {
        $digits = Phone::digits($raw);
        if (str_starts_with(trim($raw), '+')) {
            return '+'.$digits;
        }
        if (str_starts_with($digits, '00')) {
            return '+'.substr($digits, 2);
        }
        $india = $exophone === null || str_starts_with($exophone, '+91');
        if ($india && strlen($digits) === 11 && $digits[0] === '0') {
            return '+91'.substr($digits, 1);
        }
        if ($india && strlen($digits) === 10) {
            return '+91'.$digits;
        }

        return '+'.$digits;
    }

    public function download(ChannelConnection $c, array $media): ?array
    {
        return null; // Exotel SMS has no files
    }

    public function webhookUrl(ChannelConnection $c): string
    {
        return rtrim((string) config('app.url'), '/').'/api/v1/webhooks/channels/'.$c->id.'/exotel/'.$c->secret('webhook_token');
    }
}
