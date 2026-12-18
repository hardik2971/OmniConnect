<?php

namespace App\Services\Channels;

use App\Exceptions\WhatsAppException;
use App\Models\Business;
use App\Models\ChannelConnection;
use App\Models\ChatWidget;
use App\Models\Conversation;
use App\Models\User;
use App\Services\Subscriptions\EntitlementService;
use App\Support\Tenant;
use Illuminate\Support\Facades\Log;

/** Settings, Channels: connect, rename and disconnect the outside channels. */
class ChannelConnectionService
{
    public function connect(string $type, array $input, User $user): ChannelConnection
    {
        $driver = Channels::driver($type);
        $found = $driver->check($input);
        $taken = ChannelConnection::withoutGlobalScopes()->where('type', $type)->where('external_id', $found['external_id'])
            ->where('business_id', '!=', Tenant::idOrFail())->where('status', ChannelConnection::CONNECTED)->exists();
        if ($taken) {
            throw new WhatsAppException('This account is already connected to another workspace. Disconnect it there first.', null, 409);
        }
        $c = ChannelConnection::firstOrNew(['type' => $type, 'external_id' => $found['external_id']]);
        if ($c->status !== ChannelConnection::CONNECTED) {
            // A new connection takes a channel slot of the plan; reconnecting one already connected doesn't.
            app(EntitlementService::class)->enforceLimit(Tenant::idOrFail(), 'channels_max', 1,
                "You've reached your plan's limit of {limit} connected channels. Disconnect one or upgrade.");
        }
        $c->fill([
            'name' => mb_substr(trim((string) ($input['name'] ?? '')) ?: ($c->exists ? $c->name : $found['name']), 0, 100),
            'credentials' => $found['credentials'], 'details' => array_filter($found['details']), 'status' => ChannelConnection::DISCONNECTED,
            'last_error' => null, 'created_by' => $user->id,
        ])->save();
        $driver->activate($c); // throws before anything is shown as connected
        $c->update(['status' => ChannelConnection::CONNECTED]);

        return $c;
    }

    public function disconnect(ChannelConnection $c): void
    {
        try {
            Channels::driver($c->type)->deactivate($c);
        } catch (\Throwable $e) {
            // The account may be closed or its password changed; it must still be possible to remove it here.
            Log::info('Channel could not be told about the disconnect', ['connection_id' => $c->id, 'error' => $e->getMessage()]);
        }
        $c->update(['status' => ChannelConnection::DISCONNECTED, 'credentials' => null, 'last_error' => null]);
    }

    public function format(ChannelConnection $c): array
    {
        return ['id' => $c->id, 'type' => $c->type, 'type_label' => Conversation::CHANNELS[$c->type], 'name' => $c->name, 'external_id' => $c->external_id,
            'details' => (object) ($c->details ?? []), 'last_error' => $c->last_error,
            'last_inbound_at' => $c->last_inbound_at?->toIso8601String(), 'created_at' => $c->created_at?->toIso8601String(),
            'is_enabled' => $c->isEnabled(), 'credentials' => $this->masked($c),
            // Messenger and Instagram arrive at the one address of our Meta app; Telegram and Twilio have one per connection.
            'webhook_url' => in_array($c->type, [Conversation::TELEGRAM, Conversation::SMS], true) ? ChannelDriver::webhookUrl($c) : null,
            // Email: when the mailbox was last read.
            'last_checked_at' => $c->sync_state['last_polled_at'] ?? null];
    }

    /**
     * Renames, switches on/off and replaces the keys of a connected channel. New keys are checked and the
     * webhook registered again exactly as when connecting; they must belong to the same bot or number.
     */
    public function update(ChannelConnection $c, array $input): ChannelConnection
    {
        if (array_key_exists('name', $input)) {
            $c->name = mb_substr(trim((string) $input['name']), 0, 100);
        }
        if (array_key_exists('is_enabled', $input)) {
            $c->is_enabled = (bool) $input['is_enabled'];
        }
        $keys = array_filter(array_intersect_key($input, array_flip(self::EDITABLE_KEYS[$c->type] ?? [])), fn ($v) => is_string($v) && trim($v) !== '');
        if (! $keys) {
            $c->save();

            return $c;
        }
        $driver = Channels::driver($c->type);
        // A field left empty keeps its saved value; the SMS number itself can't change (that is another channel).
        $found = $driver->check($keys + ($c->credentials ?? []) + ['phone_number' => $c->external_id]);
        if ((string) $found['external_id'] !== (string) $c->external_id) {
            throw new WhatsAppException(match ($c->type) {
                Conversation::TELEGRAM => 'This token belongs to a different bot. Connect that bot as a new channel instead.',
                Conversation::EMAIL => 'This is a different email address. Connect it as a new channel instead.',
                default => 'These keys are for a different number. Connect that number as a new channel instead.',
            }, null, 422);
        }
        $before = $c->credentials;
        $c->credentials = $found['credentials'];
        try {
            $driver->activate($c); // registers the webhook with the new keys
        } catch (\Throwable $e) {
            $c->credentials = $before;
            throw $e;
        }
        $c->details = array_filter($found['details']) + ($c->details ?? []);
        $c->last_error = null;
        $c->save();

        return $c;
    }

    /** Keys a connected channel can replace. Messenger and Instagram renew theirs by signing in to Facebook again. */
    public const EDITABLE_KEYS = [
        Conversation::TELEGRAM => ['bot_token'],
        Conversation::SMS => ['account_sid', 'auth_token'],
        Conversation::EMAIL => ['from_name', 'smtp_host', 'smtp_port', 'smtp_encryption', 'smtp_username', 'smtp_password',
            'imap_host', 'imap_port', 'imap_encryption', 'imap_username', 'imap_password'],
    ];

    /** Saved settings that are not secret and are shown whole (email servers, ports, user names). */
    public const VISIBLE_KEYS = ['from_name', 'smtp_host', 'smtp_port', 'smtp_encryption', 'smtp_username', 'imap_host', 'imap_port', 'imap_encryption', 'imap_username'];

    /** Saved keys with all but the last four characters hidden. Secrets never go to the browser. */
    private function masked(ChannelConnection $c): array
    {
        $out = [];
        foreach (self::EDITABLE_KEYS[$c->type] ?? [] as $key) {
            $v = $c->secret($key);
            $out[$key] = $v === '' ? null : (in_array($key, self::VISIBLE_KEYS, true) ? $v : str_repeat('•', 8).substr($v, -4));
        }

        return $out;
    }

    /** The whole page: the two channels with their own settings page, then the outside ones. */
    public function overview(): array
    {
        $business = Business::findOrFail(Tenant::idOrFail());

        return [
            'whatsapp' => $this->whatsapp($business),
            'website' => ['active_widgets' => ChatWidget::where('is_active', true)->count()],
            'connections' => ChannelConnection::where('status', ChannelConnection::CONNECTED)->orderBy('created_at')->get()->map(fn ($c) => $this->format($c))->all(),
            'available' => collect(array_keys(Channels::DRIVERS))->mapWithKeys(fn ($t) => [$t => $this->isAvailable($t)])->all(),
        ];
    }

    /**
     * Switches the main WhatsApp number on or off, like a connection's is_enabled: off, messages still arrive in the
     * inbox, but nothing is sent on WhatsApp (inbox, campaigns, chatbots) and no automation answers.
     */
    public function setWhatsappEnabled(bool $on): array
    {
        $business = Business::findOrFail(Tenant::idOrFail());
        $business->forceFill(['whatsapp_enabled' => $on])->save();

        return $this->whatsapp($business);
    }

    private function whatsapp(Business $business): array
    {
        return ['connected' => (bool) $business->isChannelConnected(), 'phone_number' => $business->phone_number, 'is_enabled' => $business->isWhatsappEnabled()];
    }

    /** Messenger and Instagram run through our own Meta app, which must be set up on the server. */
    public function isAvailable(string $type): bool
    {
        return ! in_array($type, [Conversation::MESSENGER, Conversation::INSTAGRAM], true)
            || config('services.meta.app_id') && config('services.meta.app_secret');
    }
}
