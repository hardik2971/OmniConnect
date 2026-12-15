<?php

namespace App\Services\Channels;

use App\Exceptions\WhatsAppException;
use App\Models\Business;
use App\Models\ChannelConnection;
use App\Models\ChatWidget;
use App\Models\Conversation;
use App\Models\User;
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
            'last_inbound_at' => $c->last_inbound_at?->toIso8601String(), 'created_at' => $c->created_at?->toIso8601String()];
    }

    /** The whole page: the two channels with their own settings page, then the outside ones. */
    public function overview(): array
    {
        $business = Business::findOrFail(Tenant::idOrFail());

        return [
            'whatsapp' => ['connected' => (bool) $business->isChannelConnected(), 'phone_number' => $business->phone_number],
            'website' => ['active_widgets' => ChatWidget::where('is_active', true)->count()],
            'connections' => ChannelConnection::where('status', ChannelConnection::CONNECTED)->orderBy('created_at')->get()->map(fn ($c) => $this->format($c))->all(),
            'available' => collect(array_keys(Channels::DRIVERS))->mapWithKeys(fn ($t) => [$t => $this->isAvailable($t)])->all(),
        ];
    }

    /** Messenger and Instagram run through our own Meta app, which must be set up on the server. */
    public function isAvailable(string $type): bool
    {
        return ! in_array($type, [Conversation::MESSENGER, Conversation::INSTAGRAM], true)
            || config('services.meta.app_id') && config('services.meta.app_secret');
    }
}
