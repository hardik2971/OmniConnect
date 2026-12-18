<?php

namespace App\Services\Channels;

use App\Exceptions\WhatsAppException;
use App\Models\ChannelConnection;
use App\Models\Contact;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;

/**
 * What one outside channel needs to know: how to check an account, send a message and read what arrives.
 *
 * Outgoing message: text, options[{id, title}], media{type, url, mime, name}, location{latitude, longitude, name, address},
 *   reply_to (the outside message id).
 * Incoming event: kind message | status | read. A message has from, name, username, id, text, option, media{type, name, …}
 *   and location. A status has id, status, error. A read has from and at.
 */
abstract class ChannelDriver
{
    /** Longest text the channel accepts in one message. */
    public const TEXT_LIMIT = 4000;

    /** Campaigns may send on this channel (Campaigns, Send on). */
    public const CAMPAIGNS = true;

    /** Campaigns may attach a picture or file on this channel. */
    public const CAMPAIGN_MEDIA = true;

    /** Campaign messages per second through one connection. */
    public const CAMPAIGN_RATE = 20;

    /**
     * Where a campaign reaches a contact who never wrote to this connection, or null when only people who wrote first
     * can be reached (Telegram, Messenger, Instagram). An SMS number reaches any phone number.
     */
    public function campaignAddress(Contact $contact): ?string
    {
        return null;
    }

    /** Campaign messages per second through this connection (a provider may be slower than the channel's default). */
    public function campaignRate(ChannelConnection $c): int
    {
        return static::CAMPAIGN_RATE;
    }

    /** @return array{external_id: string, name: string, credentials: array, details: array} */
    abstract public function check(array $input): array;

    /** Asks the channel to send its messages here. */
    abstract public function activate(ChannelConnection $c): void;

    abstract public function deactivate(ChannelConnection $c): void;

    /** @return ?string the outside id of the (last) message */
    abstract public function send(ChannelConnection $c, string $to, array $message): ?string;

    /** @return array<int, array> incoming events */
    abstract public function events(ChannelConnection $c, array $payload): array;

    /** @return array{0: string, 1: ?string}|null [contents, mime type] of a file a customer sent */
    public function download(ChannelConnection $c, array $media): ?array
    {
        return null;
    }

    /** The customer's name, when the message itself doesn't have it. */
    public function customerName(ChannelConnection $c, string $externalId): ?string
    {
        return null;
    }

    public static function webhookUrl(ChannelConnection $c): string
    {
        return rtrim((string) config('app.url'), '/').'/api/v1/webhooks/channels/'.$c->id;
    }

    /** Splits a long text at line or word ends. */
    protected static function parts(string $text): array
    {
        $parts = [];
        while (mb_strlen($text) > static::TEXT_LIMIT) {
            $head = mb_substr($text, 0, static::TEXT_LIMIT);
            $cut = max((int) mb_strrpos($head, "\n"), (int) mb_strrpos($head, ' '));
            $cut = $cut > static::TEXT_LIMIT / 2 ? $cut : static::TEXT_LIMIT;
            $parts[] = rtrim(mb_substr($text, 0, $cut));
            $text = ltrim(mb_substr($text, $cut));
        }
        if ($text !== '') {
            $parts[] = $text;
        }

        return $parts;
    }

    protected static function place(array $l): string
    {
        return implode("\n", array_filter([$l['name'] ?? null, $l['address'] ?? null, 'https://maps.google.com/?q='.$l['latitude'].','.$l['longitude']]));
    }

    /** The outside service has to fetch the file itself, so the link must work from the internet. */
    protected static function publicLink(array $media): string
    {
        $url = (string) ($media['url'] ?? '');
        if (! str_starts_with($url, 'https://') || preg_match('#^https://(localhost|127\.|10\.|192\.168\.)#', $url)) {
            throw new WhatsAppException('This file can\'t be sent: the channel needs a public https link to it.', null, 422);
        }

        return $url;
    }

    /** Runs a request and hides the address, which can hold a secret, from connection errors. */
    protected static function reach(string $service, callable $request): Response
    {
        try {
            return $request();
        } catch (ConnectionException) {
            throw new WhatsAppException($service.' could not be reached. Try again in a moment.', null, 502);
        }
    }
}
