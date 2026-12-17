<?php

namespace App\Services\Channels;

use App\Exceptions\WhatsAppException;
use App\Models\ChannelConnection;
use App\Models\Contact;
use App\Support\Phone;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/** An SMS number at Twilio. */
class SmsDriver extends ChannelDriver
{
    public const TEXT_LIMIT = 1500;

    /** Twilio queues what a number can't send at once; keep that queue short. */
    public const CAMPAIGN_RATE = 10;

    private const API = 'https://api.twilio.com/2010-04-01/Accounts/';

    public function check(array $input): array
    {
        $sid = trim((string) ($input['account_sid'] ?? ''));
        $token = trim((string) ($input['auth_token'] ?? ''));
        $number = '+'.Phone::digits((string) ($input['phone_number'] ?? ''));
        if (! preg_match('/^AC[0-9a-f]{32}$/i', $sid)) {
            throw new WhatsAppException('The account SID starts with AC and has 34 characters.', null, 422);
        }
        $found = $this->api($sid, $token, 'get', '/IncomingPhoneNumbers.json', ['PhoneNumber' => $number])->json('incoming_phone_numbers.0');
        if (! $found) {
            throw new WhatsAppException("The number $number is not in this Twilio account.", null, 422);
        }
        if (! ($found['capabilities']['sms'] ?? false)) {
            throw new WhatsAppException("The number $number can't send SMS.", null, 422);
        }

        return [
            'external_id' => $number, 'name' => (string) (($found['friendly_name'] ?? '') ?: $number),
            'credentials' => ['account_sid' => $sid, 'auth_token' => $token, 'number_sid' => $found['sid']],
            'details' => ['phone_number' => $number, 'provider' => 'twilio'],
        ];
    }

    public function activate(ChannelConnection $c): void
    {
        $this->numberSettings($c, ['SmsUrl' => self::webhookUrl($c), 'SmsMethod' => 'POST']);
    }

    public function deactivate(ChannelConnection $c): void
    {
        $this->numberSettings($c, ['SmsUrl' => '']);
    }

    public function campaignAddress(Contact $contact): ?string
    {
        $digits = Phone::digits((string) $contact->wa_id);

        return strlen($digits) >= 8 && strlen($digits) <= 15 ? '+'.$digits : null;
    }

    public function send(ChannelConnection $c, string $to, array $m): ?string
    {
        $text = empty($m['location']) ? (string) ($m['text'] ?? '') : self::place($m['location']);
        // SMS has no buttons: the customer answers with a number (see ChannelInboundService).
        foreach ($m['options'] ?? [] as $i => $o) {
            $text .= ($i ? "\n" : "\n\n").($i + 1).'. '.$o['title'];
        }
        $link = empty($m['media']) ? null : self::publicLink($m['media']);
        // Pictures inside a text message work only in the US and Canada; elsewhere a link is sent.
        $asPicture = $link && str_starts_with($to, '+1');
        if ($link && ! $asPicture) {
            $text .= "\n".$link;
        }
        $id = null;
        foreach (self::parts(trim($text)) ?: [''] as $i => $part) {
            $body = ['From' => $c->external_id, 'To' => $to, 'Body' => $part, 'StatusCallback' => self::webhookUrl($c)];
            if ($asPicture && $i === 0) {
                $body['MediaUrl'] = $link;
            }
            $id = $this->api($c->secret('account_sid'), $c->secret('auth_token'), 'post', '/Messages.json', $body)->json('sid') ?? $id;
        }

        return $id;
    }

    public function events(ChannelConnection $c, array $p): array
    {
        if (empty($p['MessageSid'])) {
            return [];
        }
        if (! empty($p['MessageStatus'])) {
            $status = match ($p['MessageStatus']) {
                'delivered' => 'delivered',
                'undelivered', 'failed' => 'failed',
                default => null,
            };

            return $status ? [['kind' => 'status', 'id' => (string) $p['MessageSid'], 'status' => $status,
                'error' => $status === 'failed' ? 'The SMS was not delivered'.(empty($p['ErrorCode']) ? '.' : ' (Twilio error '.$p['ErrorCode'].').') : null]] : [];
        }
        if (empty($p['From'])) {
            return [];
        }
        $event = ['kind' => 'message', 'id' => (string) $p['MessageSid'], 'from' => (string) $p['From'], 'phone' => (string) $p['From'], 'text' => $p['Body'] ?? null];
        $events = [];
        for ($i = 0; $i < min((int) ($p['NumMedia'] ?? 0), 10); $i++) {
            $mime = (string) ($p["MediaContentType$i"] ?? '');
            $events[] = ['id' => $event['id'].($i ? '-'.$i : ''), 'text' => $i ? null : $event['text'],
                'media' => ['type' => strtok($mime, '/') === 'image' ? 'image' : 'document', 'url' => (string) ($p["MediaUrl$i"] ?? ''), 'mime' => $mime]] + $event;
        }

        return $events ?: [$event];
    }

    public function download(ChannelConnection $c, array $media): ?array
    {
        // The account's password goes with the request, so only to Twilio.
        if (! str_starts_with($media['url'], 'https://api.twilio.com/')) {
            return null;
        }
        $res = self::reach('Twilio', fn () => Http::withBasicAuth($c->secret('account_sid'), $c->secret('auth_token'))->timeout(40)->get($media['url']));

        return $res->successful() ? [$res->body(), $media['mime'] ?: null] : null;
    }

    /** Twilio signs the full address followed by every field in name order. */
    public static function signature(string $authToken, string $url, array $fields): string
    {
        ksort($fields);
        foreach ($fields as $k => $v) {
            $url .= $k.(is_scalar($v) ? $v : '');
        }

        return base64_encode(hash_hmac('sha1', $url, $authToken, true));
    }

    public function numberSettings(ChannelConnection $c, array $fields): void
    {
        $this->api($c->secret('account_sid'), $c->secret('auth_token'), 'post', '/IncomingPhoneNumbers/'.$c->secret('number_sid').'.json', $fields);
    }

    public function api(string $sid, string $token, string $method, string $path, array $data = []): Response
    {
        $res = self::reach('Twilio', fn () => Http::withBasicAuth($sid, $token)->asForm()->acceptJson()->timeout(20)->{$method}(self::API.$sid.$path, $data));
        if (! $res->successful()) {
            throw new WhatsAppException($res->status() === 401
                ? 'Twilio doesn\'t accept this account SID and auth token.'
                : 'Twilio: '.($res->json('message') ?: 'the request failed.'), null, 422);
        }

        return $res;
    }
}
