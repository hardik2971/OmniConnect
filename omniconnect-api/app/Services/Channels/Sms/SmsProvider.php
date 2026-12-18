<?php

namespace App\Services\Channels\Sms;

use App\Models\ChannelConnection;

/**
 * The company behind an SMS number (Twilio or Exotel). The SMS channel itself (SmsDriver) writes the text, splits
 * it and picks the provider of the connection; the provider checks keys, sends one part and reads its webhooks.
 */
interface SmsProvider
{
    /** @return array{external_id: string, name: string, credentials: array, details: array} */
    public function check(array $input): array;

    public function activate(ChannelConnection $c): void;

    public function deactivate(ChannelConnection $c): void;

    /** A picture can go inside the message to this number (else a link to it is added to the text). */
    public function sendsPicture(string $to): bool;

    /** @return ?string the provider's id of the message */
    public function sendPart(ChannelConnection $c, string $to, string $body, ?string $picture, array $message): ?string;

    /** @return array<int, array> incoming events, as ChannelDriver::events */
    public function events(ChannelConnection $c, array $payload): array;

    /** @return array{0: string, 1: ?string}|null */
    public function download(ChannelConnection $c, array $media): ?array;

    /** Where the provider sends incoming messages and delivery reports for this connection. */
    public function webhookUrl(ChannelConnection $c): string;
}
