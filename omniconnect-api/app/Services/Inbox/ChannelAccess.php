<?php

namespace App\Services\Inbox;

use App\Enums\Role;
use App\Models\Business;
use App\Models\BusinessUser;
use App\Models\ChannelConnection;
use App\Models\ChannelIdentity;
use App\Models\Conversation;
use App\Models\User;
use App\Support\Tenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

/**
 * Which channels a teammate may work on. A membership's channel_access holds keys: "whatsapp" (the workspace number),
 * "webchat" (website chat) and channel connection ids (a Telegram bot, an SMS number, a Page, an Instagram account).
 * Null means every channel; owners and administrators always have every channel.
 * A chat on a connection channel belongs to the connections its customer has written to (channel identities).
 */
class ChannelAccess
{
    public const WHATSAPP = Conversation::WHATSAPP;

    public const WEBCHAT = Conversation::WEBCHAT;

    /** @var array<string, ?array> memo per business:user */
    private array $memo = [];

    /** The keys a member is limited to, or null for every channel. */
    public function restriction(User $user, ?string $businessId = null): ?array
    {
        $businessId ??= Tenant::id();
        if (! $businessId) {
            return null;
        }
        $key = $businessId.':'.$user->id;
        if (! array_key_exists($key, $this->memo)) {
            $m = BusinessUser::where('business_id', $businessId)->where('user_id', $user->id)->first(['roles', 'channel_access']);
            $this->memo[$key] = $m ? self::effective($m) : null;
        }

        return $this->memo[$key];
    }

    /** A membership's stored limit, ignoring it for owners and administrators. */
    public static function effective(BusinessUser $m): ?array
    {
        if ($m->channel_access === null || array_intersect((array) ($m->roles ?? []), Role::superRoles())) {
            return null;
        }

        return array_values((array) $m->channel_access);
    }

    /** Narrows a conversations query to the chats the member may open. */
    public function apply(Builder $query, User $user): Builder
    {
        $keys = $this->restriction($user);
        if ($keys === null) {
            return $query;
        }
        $table = $query->getModel()->getTable();
        $connections = $this->connectionsByType($keys);

        return $query->where(function (Builder $w) use ($keys, $table, $connections) {
            $w->whereRaw('1 = 0');
            if (in_array(self::WHATSAPP, $keys, true)) {
                $w->orWhere(fn ($q) => $q->whereNull("$table.channel")->orWhere("$table.channel", self::WHATSAPP));
            }
            if (in_array(self::WEBCHAT, $keys, true)) {
                $w->orWhere("$table.channel", self::WEBCHAT);
            }
            foreach ($connections as $type => $ids) {
                $w->orWhere(fn ($q) => $q->where("$table.channel", $type)->whereIn("$table.contact_id",
                    ChannelIdentity::query()->select('contact_id')->whereIn('channel_connection_id', $ids)));
            }
        });
    }

    public function canAccess(User $user, Conversation $c): bool
    {
        $keys = $this->restriction($user, $c->business_id);

        return $keys === null || (bool) array_intersect($keys, $this->keysFor($c));
    }

    /** 404 for a chat the member may not open (as if it did not exist). */
    public function ensure(User $user, Conversation $c): Conversation
    {
        if (! $this->canAccess($user, $c)) {
            abort(404, 'Conversation not found.');
        }

        return $c;
    }

    /** The keys that give access to a conversation. */
    public function keysFor(Conversation $c): array
    {
        $channel = $c->channel ?? self::WHATSAPP;
        if ($channel === self::WHATSAPP || $channel === self::WEBCHAT) {
            return [$channel];
        }

        return ChannelIdentity::withoutGlobalScope('business')->where('business_id', $c->business_id)->where('contact_id', $c->contact_id)
            ->whereIn('channel_connection_id', ChannelConnection::withoutGlobalScope('business')->where('business_id', $c->business_id)->where('type', $channel)->select('id'))
            ->pluck('channel_connection_id')->all();
    }

    /** Leaves only the users who may open the conversation (for notifications and assignment). */
    public function filterUsers(Conversation $c, array $userIds): array
    {
        $userIds = array_values(array_unique(array_filter($userIds)));
        if (! $userIds) {
            return [];
        }
        $limited = BusinessUser::where('business_id', $c->business_id)->whereIn('user_id', $userIds)->whereNotNull('channel_access')->get(['user_id', 'roles', 'channel_access'])
            ->mapWithKeys(fn (BusinessUser $m) => [$m->user_id => self::effective($m)])->filter(fn ($keys) => $keys !== null);
        if ($limited->isEmpty()) {
            return $userIds;
        }
        $keys = $this->keysFor($c);

        return array_values(array_filter($userIds, fn ($id) => ! $limited->has($id) || array_intersect($limited[$id], $keys)));
    }

    /**
     * Every channel a member can be limited to, for the team settings picker.
     *
     * @return array<int, array{key: string, channel: string, name: string, connection_id: ?string, status: string, is_enabled: bool}>
     */
    public function options(): array
    {
        $out = [
            ['key' => self::WHATSAPP, 'channel' => self::WHATSAPP, 'name' => 'WhatsApp', 'connection_id' => null, 'status' => 'connected', 'is_enabled' => Business::query()->find(Tenant::id())?->isWhatsappEnabled() ?? true],
            ['key' => self::WEBCHAT, 'channel' => self::WEBCHAT, 'name' => 'Website chat', 'connection_id' => null, 'status' => 'connected', 'is_enabled' => true],
        ];
        foreach (ChannelConnection::query()->orderBy('type')->orderBy('name')->get() as $c) {
            $out[] = ['key' => $c->id, 'channel' => $c->type, 'name' => (string) ($c->name ?: Conversation::CHANNELS[$c->type] ?? $c->type),
                'connection_id' => $c->id, 'status' => (string) $c->status, 'is_enabled' => $c->isEnabled()];
        }

        return $out;
    }

    /** Checks a requested list. Null or an empty list = every channel. */
    public function clean(?array $keys): ?array
    {
        if ($keys === null) {
            return null;
        }
        $keys = array_values(array_unique(array_filter(array_map(fn ($k) => is_string($k) ? trim($k) : '', $keys))));
        if (! $keys) {
            return null;
        }
        $connections = array_values(array_diff($keys, [self::WHATSAPP, self::WEBCHAT]));
        $known = $connections ? ChannelConnection::query()->whereIn('id', $connections)->pluck('id')->all() : [];
        if (array_diff($connections, $known)) {
            throw ValidationException::withMessages(['channel_access' => 'Choose channels connected to this workspace.']);
        }

        return $keys;
    }

    public function forget(): void
    {
        $this->memo = [];
    }

    /** @return array<string, string[]> connection ids grouped by channel type */
    private function connectionsByType(array $keys): array
    {
        $ids = array_values(array_diff($keys, [self::WHATSAPP, self::WEBCHAT]));
        if (! $ids) {
            return [];
        }

        return ChannelConnection::query()->whereIn('id', $ids)->get(['id', 'type'])
            ->groupBy('type')->map(fn ($g) => $g->pluck('id')->all())->all();
    }
}
