<?php

namespace App\Services\Campaigns;

use App\Models\Business;
use App\Models\Campaign;
use App\Models\ChannelConnection;
use App\Models\ChannelIdentity;
use App\Models\Contact;
use App\Models\Conversation;
use App\Services\Channels\ChannelDriver;
use App\Services\Channels\Channels;
use App\Support\Tenant;
use Illuminate\Support\Str;

/**
 * The channels a campaign can send on: the workspace's WhatsApp number ("whatsapp") and every channel connection whose
 * driver allows campaigns (ChannelDriver::CAMPAIGNS). Answers who each channel can reach:
 * - WhatsApp: a valid number; a message that is not a template only within 24 hours of the customer's last message.
 * - A connection: people who wrote to it (a channel identity), or anyone the driver has an address for
 *   (ChannelDriver::campaignAddress, e.g. any phone number for SMS); channels in Conversation::WINDOW_CHANNELS
 *   (Messenger, Instagram) only within 24 hours of the customer's last message, because Meta refuses marketing outside it.
 * A channel is described as ['key', 'type', 'name', 'connection' => ?ChannelConnection]. Runs in the current tenant.
 */
class CampaignChannels
{
    public const WHATSAPP = Campaign::CHANNEL_WHATSAPP;

    /** Why a channel can't take a message (skip reasons; the details page explains each). */
    public const NOT_CONNECTED = 'not_connected';

    public const SWITCHED_OFF = 'switched_off';

    public const REMOVED = 'channel_removed';

    public const NO_NUMBER = 'no_number';

    public const NO_ADDRESS = 'no_address';

    public const NOT_ON_CHANNEL = 'not_on_channel';

    public const WINDOW_CLOSED = 'window_closed';

    public const ADDRESS_TAKEN = 'address_taken';

    public const EMAIL_UNSUBSCRIBED = 'email_unsubscribed';

    public function __construct(private AudienceResolver $audience) {}

    public static function supports(string $type): bool
    {
        $driver = Channels::DRIVERS[$type] ?? null;

        return $driver !== null && $driver::CAMPAIGNS;
    }

    public static function label(string $type): string
    {
        return Conversation::CHANNELS[$type] ?? Str::headline($type);
    }

    public static function supportsMedia(string $type): bool
    {
        return $type === self::WHATSAPP || (self::supports($type) && (Channels::DRIVERS[$type])::CAMPAIGN_MEDIA);
    }

    /** Messages per second the channel takes from one campaign. */
    public static function rate(string $type): int
    {
        if ($type === self::WHATSAPP) {
            return CampaignDispatcher::chunkSize();
        }

        return max(1, (int) (self::supports($type) ? (Channels::DRIVERS[$type])::CAMPAIGN_RATE : 1));
    }

    /** Messages per second one connection takes from a campaign: its provider can be slower (an Exotel SMS number). */
    public static function rateFor(ChannelConnection $c): int
    {
        return self::supports($c->type) ? max(1, min(self::rate($c->type), Channels::driver($c->type)->campaignRate($c))) : 1;
    }

    /** Meta only allows messages within 24 hours of the customer's last one on these channels. */
    public static function windowChannel(string $type): bool
    {
        return in_array($type, Conversation::WINDOW_CHANNELS, true);
    }

    /** The driver gives an address for contacts who never wrote (SMS: their phone number). */
    public static function reachesAnyone(string $type): bool
    {
        $driver = Channels::DRIVERS[$type] ?? null;

        return $driver !== null && (new \ReflectionMethod($driver, 'campaignAddress'))->getDeclaringClass()->getName() !== ChannelDriver::class;
    }

    /** @return array{key: string, type: string, name: string, connection: ?ChannelConnection}|null */
    public function find(string $key): ?array
    {
        if ($key === self::WHATSAPP) {
            return ['key' => self::WHATSAPP, 'type' => self::WHATSAPP, 'name' => 'WhatsApp', 'connection' => null];
        }
        $c = Str::isUuid($key) ? ChannelConnection::query()->find($key) : null;
        if (! $c || ! self::supports($c->type)) {
            return null;
        }

        return ['key' => $c->id, 'type' => $c->type, 'name' => (string) ($c->name ?: self::label($c->type)), 'connection' => $c];
    }

    /** Why the channel can't send anything right now, or null. */
    public function unavailable(array $ch): ?string
    {
        if ($ch['type'] === self::WHATSAPP) {
            $business = Business::query()->find(Tenant::idOrFail());
            if (! $business?->isChannelConnected()) {
                return self::NOT_CONNECTED;
            }

            return $business->isWhatsappEnabled() ? null : self::SWITCHED_OFF;
        }
        $c = $ch['connection'];
        if ($c->status !== ChannelConnection::CONNECTED) {
            return self::NOT_CONNECTED;
        }

        return $c->isEnabled() ? null : self::SWITCHED_OFF;
    }

    /** Whether a step of this campaign on this channel needs the customer's 24-hour window to be open. */
    public static function needsWindow(string $type, bool $primary, ?string $reachMethod, bool $hasTemplate): bool
    {
        if ($type === self::WHATSAPP) {
            // First channel: as the campaign was set up. A fallback: the template when there is one, else the text.
            return $primary ? $reachMethod !== Campaign::REACH_TEMPLATE : ! $hasTemplate;
        }

        return self::windowChannel($type);
    }

    public static function campaignNeedsWindow(Campaign $c, string $type, bool $primary): bool
    {
        return self::needsWindow($type, $primary, $c->reach_method, (bool) $c->message_template_id);
    }

    /** Some channel of the campaign can send now (older WhatsApp-only campaigns: the number is connected). */
    public function canSend(Campaign $c): bool
    {
        if (! $c->isMultiChannel()) {
            $business = Business::query()->find($c->business_id);

            return $business && $business->isChannelConnected() && $business->isWhatsappEnabled();
        }
        foreach ($c->cascade() as $key) {
            $ch = $this->find($key);
            if ($ch && ! $this->unavailable($ch)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The channels for the campaign wizard.
     *
     * @return array<int, array<string, mixed>>
     */
    public function options(): array
    {
        $whatsapp = $this->find(self::WHATSAPP);
        $off = $this->unavailable($whatsapp);
        $out = [[
            'key' => self::WHATSAPP, 'channel' => self::WHATSAPP, 'name' => 'WhatsApp', 'connection_id' => null,
            'reach' => 'any_number', 'window' => 'written_only', 'supports_media' => true, 'supports_templates' => true,
            'rate_per_second' => self::rate(self::WHATSAPP), 'can_send' => $off === null, 'reason' => $off,
        ]];
        $connections = ChannelConnection::query()->where('status', ChannelConnection::CONNECTED)->orderBy('type')->orderBy('name')->get();
        foreach ($connections as $c) {
            if (! self::supports($c->type)) {
                continue;
            }
            $ch = $this->find($c->id);
            $off = $this->unavailable($ch);
            $out[] = [
                'key' => $c->id, 'channel' => $c->type, 'name' => $ch['name'], 'connection_id' => $c->id,
                'reach' => self::reachesAnyone($c->type) ? ($c->type === Conversation::SMS ? 'any_number' : 'any_address') : 'existing_contacts',
                'window' => self::windowChannel($c->type) ? 'always' : 'none',
                'supports_media' => self::supportsMedia($c->type), 'supports_templates' => false,
                'rate_per_second' => self::rateFor($c), 'can_send' => $off === null, 'reason' => $off,
            ];
        }

        return $out;
    }

    /**
     * The contacts (of $ids, in order) a step on this channel can reach. $needsWindow also asks for an open 24-hour window.
     *
     * @param  string[]  $ids
     * @return string[]
     */
    public function reachable(array $ch, array $ids, bool $needsWindow): array
    {
        $out = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            if ($ch['type'] === self::WHATSAPP) {
                $ok = Contact::query()->whereIn('id', $chunk)->pluck('wa_id', 'id')
                    ->filter(fn ($waId) => AudienceResolver::normalizeNumber($waId) !== null)->keys()->flip()->all();
            } else {
                $ok = ChannelIdentity::query()->where('channel_connection_id', $ch['key'])->whereIn('contact_id', $chunk)
                    ->pluck('contact_id')->flip()->all();
                if (self::reachesAnyone($ch['type'])) {
                    $driver = Channels::driver($ch['type']);
                    $rest = array_values(array_filter($chunk, fn ($id) => ! isset($ok[$id])));
                    foreach (Contact::query()->whereIn('id', $rest)->get() as $contact) {
                        if ($driver->campaignAddress($contact) !== null) {
                            $ok[$contact->id] = true;
                        }
                    }
                }
                if ($ch['type'] === Conversation::EMAIL && $ok) {
                    $unsubscribed = Contact::query()->whereIn('id', array_keys($ok))->where('email_opted_out', true)->pluck('id')->flip()->all();
                    $ok = array_diff_key($ok, $unsubscribed);
                }
            }
            if ($needsWindow && $ok) {
                $open = Conversation::withTrashed()->whereIn('contact_id', array_keys($ok))->where('channel', $ch['type'])
                    ->where('window_expires_at', '>', now())->pluck('contact_id')->flip()->all();
                $ok = array_intersect_key($ok, $open);
            }
            foreach ($chunk as $id) {
                if (isset($ok[$id])) {
                    $out[] = $id;
                }
            }
        }

        return $out;
    }

    /** Why a step on this channel can't reach the contact now, or null when it can. */
    public function reason(array $ch, Contact $contact, bool $needsWindow): ?string
    {
        if ($ch['type'] === Conversation::EMAIL && $contact->email_opted_out) {
            return self::EMAIL_UNSUBSCRIBED; // the mail unsubscribe link: only this channel is passed over
        }
        if ($ch['type'] === self::WHATSAPP) {
            if (AudienceResolver::normalizeNumber($contact->wa_id) === null) {
                return self::NO_NUMBER;
            }
        } elseif (! ChannelIdentity::query()->where('channel_connection_id', $ch['key'])->where('contact_id', $contact->id)->exists()) {
            if (! self::reachesAnyone($ch['type'])) {
                return self::NOT_ON_CHANNEL;
            }
            if (Channels::driver($ch['type'])->campaignAddress($contact) === null) {
                return $ch['type'] === Conversation::SMS ? self::NO_NUMBER : self::NO_ADDRESS;
            }
        }
        if ($needsWindow && ! Conversation::withTrashed()->where('contact_id', $contact->id)->where('channel', $ch['type'])
            ->where('window_expires_at', '>', now())->exists()) {
            return self::WINDOW_CLOSED;
        }

        return null;
    }

    /**
     * The identity a campaign sends through on a connection. For a channel that reaches anyone, one is made from the
     * driver's address; null when that address already belongs to another contact.
     */
    public function identity(array $ch, Contact $contact): ?ChannelIdentity
    {
        $identity = ChannelIdentity::query()->where('channel_connection_id', $ch['key'])->where('contact_id', $contact->id)->latest('last_seen_at')->first();
        if ($identity) {
            return $identity;
        }
        $address = Channels::driver($ch['type'])->campaignAddress($contact);
        if ($address === null) {
            return null;
        }
        $identity = ChannelIdentity::query()->firstOrCreate(['channel_connection_id' => $ch['key'], 'external_id' => $address], ['contact_id' => $contact->id]);

        return $identity->contact_id === $contact->id ? $identity : null;
    }

    /**
     * The audience's recipients for a campaign on several channels: contacts who allow campaigns and could be reached on
     * at least one of its channels (the 24-hour window is checked when the message goes out).
     *
     * @return string[]
     */
    public function recipientIds(Campaign $c, array $spec): array
    {
        $ids = $this->audience->consentedContactIds($spec);
        $keep = [];
        foreach ($c->cascade() as $key) {
            $ch = $this->find($key);
            if (! $ch || ! $ids) {
                continue;
            }
            foreach ($this->reachable($ch, array_values(array_filter($ids, fn ($id) => ! isset($keep[$id]))), false) as $id) {
                $keep[$id] = true;
            }
        }

        return array_values(array_filter($ids, fn ($id) => isset($keep[$id])));
    }

    /**
     * Reach per channel for the wizard: how many of the audience each channel reaches now, and how many any of them does.
     *
     * @param  string[]  $fallbacks
     */
    public function reachCounts(array $spec, string $primary, array $fallbacks, ?string $reachMethod, bool $hasTemplate): array
    {
        $ids = $this->audience->consentedContactIds($spec);
        $rows = [];
        $union = [];
        foreach (array_values(array_unique(array_merge([$primary], $fallbacks))) as $i => $key) {
            $ch = $this->find($key);
            if (! $ch) {
                $rows[] = ['key' => $key, 'channel' => null, 'name' => null, 'reachable_count' => 0, 'new_count' => 0, 'reason' => self::REMOVED];

                continue;
            }
            $off = $this->unavailable($ch);
            $reached = $off ? [] : $this->reachable($ch, $ids, self::needsWindow($ch['type'], $i === 0, $reachMethod, $hasTemplate));
            $new = 0;
            foreach ($reached as $id) {
                if (! isset($union[$id])) {
                    $union[$id] = true;
                    $new++;
                }
            }
            $rows[] = ['key' => $ch['key'], 'channel' => $ch['type'], 'name' => $ch['name'], 'reachable_count' => count($reached), 'new_count' => $new, 'reason' => $off];
        }

        return ['consented_count' => count($ids), 'reachable_count' => count($union), 'channels' => $rows];
    }
}
