<?php

namespace App\Services\Channels;

use App\Models\ChannelConnection;
use App\Models\Contact;
use App\Services\Channels\Sms\ExotelSms;
use App\Services\Channels\Sms\SmsProvider;
use App\Services\Channels\Sms\TwilioSms;
use App\Support\Phone;
use Illuminate\Http\Client\Response;

/**
 * An SMS number, at Twilio or at Exotel. Both are the one channel type "sms" (inbox, campaigns, flows, access and
 * on/off work the same); the text is written here and the provider of the connection sends it.
 */
class SmsDriver extends ChannelDriver
{
    public const TEXT_LIMIT = 1500;

    /** Twilio queues what a number can't send at once; keep that queue short. */
    public const CAMPAIGN_RATE = 10;

    public const PROVIDERS = ['twilio' => TwilioSms::class, 'exotel' => ExotelSms::class];

    /** Connections saved before Exotel was added are Twilio's. */
    public static function providerOf(ChannelConnection $c): string
    {
        $p = (string) ($c->details['provider'] ?? $c->credentials['provider'] ?? 'twilio');

        return array_key_exists($p, self::PROVIDERS) ? $p : 'twilio';
    }

    public function provider(ChannelConnection|string $c): SmsProvider
    {
        return app(self::PROVIDERS[is_string($c) ? $c : self::providerOf($c)]);
    }

    public function check(array $input): array
    {
        $p = (string) ($input['provider'] ?? 'twilio');

        return $this->provider(array_key_exists($p, self::PROVIDERS) ? $p : 'twilio')->check($input);
    }

    public function activate(ChannelConnection $c): void
    {
        $this->provider($c)->activate($c);
    }

    public function deactivate(ChannelConnection $c): void
    {
        $this->provider($c)->deactivate($c);
    }

    /** Exotel takes 200 requests a minute per account; Twilio queues at 10 a second. */
    public function campaignRate(ChannelConnection $c): int
    {
        return self::providerOf($c) === 'exotel' ? ExotelSms::CAMPAIGN_RATE : self::CAMPAIGN_RATE;
    }

    public function campaignAddress(Contact $contact): ?string
    {
        $digits = Phone::digits((string) $contact->wa_id);

        return strlen($digits) >= 8 && strlen($digits) <= 15 ? '+'.$digits : null;
    }

    public function send(ChannelConnection $c, string $to, array $m): ?string
    {
        $provider = $this->provider($c);
        $text = empty($m['location']) ? (string) ($m['text'] ?? '') : self::place($m['location']);
        // SMS has no buttons: the customer answers with a number (see ChannelInboundService).
        foreach ($m['options'] ?? [] as $i => $o) {
            $text .= ($i ? "\n" : "\n\n").($i + 1).'. '.$o['title'];
        }
        $link = empty($m['media']) ? null : self::publicLink($m['media']);
        $asPicture = $link && $provider->sendsPicture($to);
        if ($link && ! $asPicture) {
            $text .= "\n".$link;
        }
        $id = null;
        foreach (self::parts(trim($text)) ?: [''] as $i => $part) {
            $id = $provider->sendPart($c, $to, $part, $asPicture && $i === 0 ? $link : null, $m) ?? $id;
        }

        return $id;
    }

    public function events(ChannelConnection $c, array $p): array
    {
        return $this->provider($c)->events($c, $p);
    }

    public function download(ChannelConnection $c, array $media): ?array
    {
        return $this->provider($c)->download($c, $media);
    }

    /** Where the provider sends this connection's messages and delivery reports. */
    public function inboundUrl(ChannelConnection $c): string
    {
        return $this->provider($c)->webhookUrl($c);
    }

    /** Twilio's request signature (also used by phone lines). */
    public static function signature(string $authToken, string $url, array $fields): string
    {
        return TwilioSms::signature($authToken, $url, $fields);
    }

    /** Twilio number settings (also used by phone lines). */
    public function numberSettings(ChannelConnection $c, array $fields): void
    {
        app(TwilioSms::class)->numberSettings($c, $fields);
    }

    /** A Twilio REST call (also used by phone lines). */
    public function api(string $sid, string $token, string $method, string $path, array $data = []): Response
    {
        return app(TwilioSms::class)->api($sid, $token, $method, $path, $data);
    }
}
