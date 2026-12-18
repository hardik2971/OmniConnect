<?php

namespace App\Services\Inbox;

use App\Enums\Role;
use App\Events\Domain\ConversationAssigned;
use App\Events\Realtime\ConversationUpdated;
use App\Events\Realtime\MessageCreated;
use App\Exceptions\WhatsAppException;
use App\Models\Business;
use App\Models\BusinessUser;
use App\Models\ChannelConnection;
use App\Models\ChatWidget;
use App\Models\ChatWidgetVisitor;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\ConversationPin;
use App\Models\ConversationTeam;
use App\Models\Message;
use App\Models\Tag;
use App\Models\Team;
use App\Models\User;
use App\Services\Bot\BotEngine;
use App\Services\Notifications\NotificationService;
use App\Services\WhatsApp\WhatsAppCloudService;
use App\Support\Phone;
use App\Support\Realtime;
use App\Support\Tenant;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Conversation lifecycle for the team inbox: find/reopen on inbound, 24h window, listing/summary,
 * status, assignment (+ notifications), tags, pins, block/unblock, transcript and activity log lines.
 */
class ConversationService
{
    public const LISTED_STATUSES = ['open', 'pending', 'solved'];

    public function __construct(
        private MessageFormatter $formatter,
        private NotificationService $notifications,
        private WhatsAppCloudService $cloud,
    ) {}

    /**
     * The contact's WhatsApp conversation, created when missing (no status change, no activity log). Someone without a
     * number keeps the chat of the channel they wrote on. Used by campaigns, automations and agent-started chats.
     */
    public function findOrCreateForContact(Contact $contact): Conversation
    {
        return Tenant::run($contact->business_id, function () use ($contact) {
            if (! $contact->wa_id && $other = Conversation::withTrashed()->where('contact_id', $contact->id)->where('channel', '!=', Conversation::WHATSAPP)->latest('last_message_at')->first()) {
                return $this->undelete($other);
            }
            $conversation = Conversation::withTrashed()->firstOrCreate(
                ['contact_id' => $contact->id, 'channel' => Conversation::WHATSAPP],
                ['business_id' => $contact->business_id, 'status' => 'open', 'is_bot_active' => false, 'is_expired' => true],
            );
            $this->undelete($conversation);
            if ($conversation->wasRecentlyCreated) {
                $this->broadcast($conversation);
            }

            return $conversation;
        });
    }

    /** The contact's chat on another channel (SMS, Telegram, Messenger, Instagram), created when missing, for agent-started chats. */
    public function findOrCreateOnChannel(Contact $contact, string $channel): Conversation
    {
        if ($channel === Conversation::WHATSAPP) {
            return $this->findOrCreateForContact($contact);
        }

        return Tenant::run($contact->business_id, function () use ($contact, $channel) {
            $conversation = Conversation::withTrashed()->firstOrCreate(
                ['contact_id' => $contact->id, 'channel' => $channel],
                ['business_id' => $contact->business_id, 'status' => 'open', 'is_bot_active' => false, 'is_expired' => true],
            );
            $this->undelete($conversation);
            if ($conversation->wasRecentlyCreated) {
                $this->broadcast($conversation);
            }

            return $conversation;
        });
    }

    private function undelete(Conversation $c, bool $forBot = false): Conversation
    {
        if ($c->trashed()) {
            $c->fill(['status' => 'open', 'resolved_at' => null, 'resolved_by' => null, 'is_bot_active' => $forBot, 'deleted_by' => null])->restore();
        }

        return $c;
    }

    /**
     * Inbound path: Pending → Open, Solved → reopened, otherwise created (bot-owned, with "opened" activity lines).
     *
     * @return array{0: Conversation, 1: bool} [conversation, isNew]
     */
    public function openForInbound(Contact $contact, string $channel = Conversation::WHATSAPP): array
    {
        $conversation = Conversation::withTrashed()->where('contact_id', $contact->id)->where('channel', $channel)->first();
        if (! $conversation || $conversation->trashed()) {
            if ($conversation) {
                $this->undelete($conversation, true); // starts again as a new chat
            } else {
                $conversation = Conversation::create([
                    'business_id' => $contact->business_id,
                    'contact_id' => $contact->id,
                    'channel' => $channel,
                    'status' => 'open',
                    'is_bot_active' => true,
                    'is_expired' => true,
                ]);
            }
            $this->seedDefaultTeam($conversation);
            $by = trim($contact->name.' '.($contact->wa_id ? '(+'.$contact->wa_id.')' : '')) ?: $contact->label();
            $this->logActivity($conversation, 'init', ['by' => $by, 'actor' => 'contact'], null, $by);
            $this->logActivity($conversation, 'assign', ['from' => '', 'to' => 'Bot'], null, 'Bot');
            $this->logActivity($conversation, 'status', ['from' => '', 'to' => 'open'], null, 'Bot');

            return [$conversation, true];
        }

        if ($conversation->status === 'pending') {
            $conversation->update(['status' => 'open']);
            $this->logActivity($conversation, 'status', ['from' => 'pending', 'to' => 'open'], null, $contact->label());
        } elseif ($conversation->status === 'solved' || $conversation->status === 'closed') {
            $conversation->update(['status' => 'open', 'resolved_at' => null, 'resolved_by' => null]);
        }

        return [$conversation, false];
    }

    /** Moves the 24h window anchor forward to a customer message's timestamp (the only place the window opens). */
    public function recordInbound(Conversation $conversation, Carbon $at): void
    {
        $last = $conversation->last_inbound_at;
        $anchor = $last && $last->gte($at) ? $last : $at;
        $expires = $anchor->copy()->addHours(Conversation::WINDOW_HOURS);
        $conversation->forceFill([
            'last_inbound_at' => $anchor,
            'window_expires_at' => $expires,
            'is_expired' => $expires->isPast(),
        ])->save();
    }

    /** Stores a "[kind:{json}]" system line in the thread (assignment/status/init/bot activity). */
    public function logActivity(Conversation $conversation, string $kind, array $data, ?string $byUserId, string $byName): Message
    {
        $data = ['kind' => $kind] + $data + ['by' => $byName];
        $message = Message::create([
            'business_id' => $conversation->business_id,
            'conversation_id' => $conversation->id,
            'direction' => 'outbound',
            'type' => 'system',
            'text' => '['.$kind.':'.json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES).']',
            'payload' => ['activity' => $data, 'by' => $byName],
            'sender_id' => $byUserId,
            'sender_type' => 'system',
            'status' => 'sent',
        ]);
        Realtime::emit(new MessageCreated($conversation->business_id, [
            'conversation_id' => $conversation->id,
            'message' => $this->formatter->formatOne($message),
        ]));

        return $message;
    }

    // ── Reads ────────────────────────────────────────────────────────────────

    public function list(array $q, User $user): LengthAwarePaginator
    {
        return $this->page($q, $user)[0];
    }

    /**
     * One page of the inbox list, and the cursor of the next page (null on the last one). Without $q['cursor'] it is
     * page $q['page'] (default 1); with it, the rows after that position. Following cursors never repeats or skips a
     * chat when others move to the top in between, so lists of any length (more than 100 chats) can be scrolled.
     * Order: this member's pinned chats first (newest pin first), then by last message, newest first; id breaks ties.
     *
     * @return array{0: LengthAwarePaginator, 1: ?string}
     */
    public function page(array $q, User $user): array
    {
        $query = $this->listQuery($q, $user);
        $perPage = min(max((int) ($q['per_page'] ?? $q['perPage'] ?? 20), 1), 100);

        if (empty($q['cursor'])) {
            $page = self::ordered($query)->paginate($perPage, ['*'], 'page', max(1, (int) ($q['page'] ?? 1)));
            $last = collect($page->items())->last();

            return [$page, $page->hasMorePages() && $last ? self::cursorFor($last) : null];
        }

        $after = self::decodeCursor((string) $q['cursor']);
        if (! $after) {
            throw ValidationException::withMessages(['cursor' => 'This list position is not valid. Reload the list.']);
        }
        $total = (clone $query)->count();
        [$pinnedAt, $lastAt, $id] = $after;
        $newer = fn (Builder $w) => $w->where('conversations.last_message_at', '<', $lastAt)
            ->orWhere(fn (Builder $x) => $x->where('conversations.last_message_at', $lastAt)->where('conversations.id', '<', $id));
        if ($pinnedAt !== null) {
            $query->where(fn (Builder $w) => $w->whereNull('cp.pinned_at')->orWhere('cp.pinned_at', '<', $pinnedAt)
                ->orWhere(fn (Builder $x) => $x->where('cp.pinned_at', $pinnedAt)->where($newer)));
        } else {
            $query->whereNull('cp.pinned_at')->where($newer);
        }
        $rows = self::ordered($query)->limit($perPage + 1)->get();
        $more = $rows->count() > $perPage;
        $rows = $rows->take($perPage)->values();
        $page = new \Illuminate\Pagination\LengthAwarePaginator($rows, $total, $perPage, max(2, (int) ($q['page'] ?? 2)));

        return [$page, $more && $rows->isNotEmpty() ? self::cursorFor($rows->last()) : null];
    }

    private static function ordered(Builder $query): Builder
    {
        return $query
            ->orderByRaw('CASE WHEN cp.pinned_at IS NULL THEN 1 ELSE 0 END')
            ->orderByDesc('cp.pinned_at')
            ->orderByDesc('conversations.last_message_at')
            ->orderByDesc('conversations.id');
    }

    /** The position after a row: [pinned_at, last_message_at, id] as stored, url-safe base64 JSON. */
    private static function cursorFor(Conversation $c): string
    {
        $pinned = $c->getRawOriginal('pinned_at');

        return rtrim(strtr(base64_encode((string) json_encode([$pinned === null ? null : (string) $pinned, (string) $c->getRawOriginal('last_message_at'), $c->id])), '+/', '-_'), '=');
    }

    /** @return array{0: ?string, 1: string, 2: string}|null */
    private static function decodeCursor(string $cursor): ?array
    {
        $json = base64_decode(strtr($cursor, '-_', '+/'), true);
        $v = $json === false ? null : json_decode($json, true);
        $date = '/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}(\.\d{1,6})?$/';
        if (! is_array($v) || count($v) !== 3 || ! array_is_list($v)
            || ! ($v[0] === null || (is_string($v[0]) && preg_match($date, $v[0])))
            || ! is_string($v[1]) || ! preg_match($date, $v[1])
            || ! is_string($v[2]) || ! preg_match('/^[0-9a-fA-F-]{1,64}$/', $v[2])) {
            return null;
        }

        return $v;
    }

    /** The inbox list with the member's filters, unordered. */
    private function listQuery(array $q, User $user): Builder
    {
        $query = Conversation::query()->accessibleBy($user)
            ->with(['contact', 'assignee:id,name', 'tags:tags.id,tags.name', 'teams:teams.id,teams.name'])
            ->whereNotNull('conversations.last_message_at')
            ->select('conversations.*')
            ->leftJoin('conversation_pins as cp', function ($join) use ($user) {
                $join->on('cp.conversation_id', '=', 'conversations.id')->where('cp.user_id', '=', $user->id);
            })
            ->addSelect(DB::raw('cp.pinned_at as pinned_at'));

        if (! empty($q['channel']) && ! in_array($q['channel'], ['all', 'calls'], true)) {
            $q['channel'] === Conversation::WHATSAPP // chats from before there were other channels have none
                ? $query->where(fn (Builder $w) => $w->whereNull('conversations.channel')->orWhere('conversations.channel', Conversation::WHATSAPP))
                : $query->where('conversations.channel', $q['channel']);
        }

        $status = $q['status'] ?? 'all';
        if ($status === 'unread') {
            $query->whereIn('conversations.status', self::LISTED_STATUSES)->where('unread_count', '>', 0)
                ->whereHas('contact', fn ($c) => $c->where('is_blocked', false));
        } elseif ($status === 'blocked') {
            $query->whereHas('contact', fn ($c) => $c->where('is_blocked', true));
        } elseif ($status && $status !== 'all') {
            $statuses = array_values(array_filter(array_map('trim', explode(',', (string) $status))));
            $query->whereIn('conversations.status', $statuses);
        } else {
            $query->whereIn('conversations.status', self::LISTED_STATUSES);
        }

        $myTeamIds = fn () => DB::table('team_user')->where('user_id', $user->id)->pluck('team_id');
        match ($q['folder'] ?? 'all') {
            'unassigned' => $query->whereNull('assignee_id'),
            'assigned' => $query->whereNotNull('assignee_id'),
            'mine', 'assigned_to_me', 'me' => $query->where('assignee_id', $user->id),
            'team', 'my_team', 'teams' => $query->whereHas('teams', fn ($t) => $t->whereIn('teams.id', $myTeamIds())),
            'favorites', 'favorite', 'starred' => $query->where('is_favorite', true),
            'bot' => $query->where('is_bot_active', true),
            'human' => $query->where('is_bot_active', false),
            'unread' => $query->where('unread_count', '>', 0),
            'expired' => $query->whereIn('conversations.channel', Conversation::WINDOW_CHANNELS)->whereNotNull('last_inbound_at')->where(fn ($w) => $w->whereNull('window_expires_at')->orWhere('window_expires_at', '<=', now())),
            default => null,
        };

        if (! empty($q['assignee_id'])) {
            $query->where('assignee_id', $q['assignee_id']);
        }
        if (! empty($q['team_id'])) {
            $query->whereHas('teams', fn ($t) => $t->where('teams.id', $q['team_id']));
        }
        if (! empty($q['tag'])) {
            $query->whereHas('tags', fn ($t) => $t->where('tags.name', $q['tag'])->orWhere('tags.id', $q['tag']));
        }

        $filters = array_filter(array_map('trim', explode(',', (string) ($q['filter'] ?? ''))));
        foreach ($filters as $filter) {
            match ($filter) {
                'favorite', 'favorites', 'starred' => $query->where('is_favorite', true),
                'bot' => $query->where('is_bot_active', true),
                'human' => $query->where('is_bot_active', false),
                'unassigned' => $query->whereNull('assignee_id'),
                'assigned' => $query->whereNotNull('assignee_id'),
                'mine' => $query->where('assignee_id', $user->id),
                'pinned' => $query->whereHas('pins', fn ($p) => $p->where('user_id', $user->id)),
                'last_24h' => $query->where('conversations.updated_at', '>=', now()->subDay()),
                'expired' => $query->whereIn('conversations.channel', Conversation::WINDOW_CHANNELS)->whereNotNull('last_inbound_at')->where(fn ($w) => $w->whereNull('window_expires_at')->orWhere('window_expires_at', '<=', now())),
                'awaiting_reply' => $query->whereNull('last_inbound_at'),
                'window_open' => $query->where(fn ($w) => $w->where('window_expires_at', '>', now())->orWhereNotIn('conversations.channel', Conversation::WINDOW_CHANNELS)),
                'unread' => $query->where('unread_count', '>', 0),
                default => null,
            };
        }

        if (($search = trim((string) ($q['search'] ?? ''))) !== '') {
            $digits = Phone::digits($search);
            $query->whereHas('contact', function (Builder $c) use ($search, $digits) {
                $c->where('name', 'like', "%{$search}%");
                if ($digits !== '') {
                    $c->orWhere('wa_id', 'like', "%{$digits}%");
                }
            });
        }

        return $query;
    }

    public function summary(User $user): array
    {
        $base = fn () => Conversation::query()->accessibleBy($user)->whereIn('status', self::LISTED_STATUSES)->whereNotNull('last_message_at')
            ->whereHas('contact', fn ($c) => $c->where('is_blocked', false));

        $all = $base()->count();
        $unread = $base()->where('unread_count', '>', 0)->count();
        $channel = fn (string $name) => [
            'total' => $base()->where('channel', $name)->count(),
            'unread' => $base()->where('channel', $name)->where('unread_count', '>', 0)->count(),
        ];

        $channels = collect(Conversation::CHANNELS)->map(fn ($label, $name) => $channel($name))->all();

        return [
            'all' => $all,
            'unread' => $unread,
            'channel_tabs' => $this->channelTabs($user, $channels),
            'unassigned' => $base()->whereNull('assignee_id')->count(),
            'assigned' => $base()->whereNotNull('assignee_id')->count(),
            'mine' => $base()->where('assignee_id', $user->id)->count(),
            'bot' => $base()->where('is_bot_active', true)->count(),
            'open' => $base()->where('status', 'open')->count(),
            'pending' => $base()->where('status', 'pending')->count(),
            'solved' => $base()->where('status', 'solved')->count(),
            'blocked' => Conversation::accessibleBy($user)->whereNotNull('last_message_at')->whereHas('contact', fn ($c) => $c->where('is_blocked', true))->count(),
            'channels' => [
                'all' => ['total' => $all, 'unread' => $unread],
            ] + $channels,
        ];
    }

    /**
     * The channels the inbox offers as tabs: those the member may work on (ChannelAccess) that are set up in the
     * workspace or already have chats the member can see.
     *
     * @param  array<string, array{total: int, unread: int}>  $counts
     * @return string[]
     */
    private function channelTabs(User $user, array $counts): array
    {
        $keys = app(ChannelAccess::class)->restriction($user);
        $allowed = fn (string $key) => $keys === null || in_array($key, $keys, true);
        $connections = ChannelConnection::query()->get(['id', 'type'])
            ->filter(fn (ChannelConnection $c) => $allowed($c->id))->pluck('type')->unique()->all();
        $business = Business::query()->find(Tenant::id());

        return array_values(array_filter(array_keys(Conversation::CHANNELS), fn (string $type) => ($counts[$type]['total'] ?? 0) > 0 || match ($type) {
            Conversation::WHATSAPP => $allowed(ChannelAccess::WHATSAPP) && (bool) $business?->isChannelConnected(),
            Conversation::WEBCHAT => $allowed(ChannelAccess::WEBCHAT) && ChatWidget::query()->exists(),
            default => in_array($type, $connections, true),
        }));
    }

    /** Wire format of a conversation row. */
    public function format(Conversation $c, ?User $viewer = null, ?bool $pinned = null, bool $withContactDetail = false): array
    {
        $c->loadMissing(['contact', 'assignee:id,name', 'tags:tags.id,tags.name', 'teams:teams.id,teams.name']);
        $last = Message::visibleIn($c)->where('type', '!=', 'system')->latest('created_at')->first();
        $contact = $c->contact;
        $mask = $viewer ? $this->shouldMaskPhones($viewer, true) : false;
        $windowState = $c->windowState();

        if ($pinned === null) {
            $pinned = $viewer ? ConversationPin::where('conversation_id', $c->id)->where('user_id', $viewer->id)->exists() : false;
        }

        $contactData = $contact ? [
            'id' => $contact->id,
            'name' => $contact->name,
            'country_code' => $contact->country_code,
            'contact_no' => $mask ? Phone::mask($contact->phone) : $contact->phone,
            'phone' => $contact->plusNumber($mask),
            'wa_id' => $mask ? Phone::mask($contact->wa_id) : $contact->wa_id,
            'email' => $contact->email,
            'company' => $contact->company,
            'lifecycle_stage' => $contact->lifecycle_stage ?? 'lead',
            'is_muted' => $contact->muted_at !== null,
            'source' => $contact->source,
            'allow_campaign' => (bool) $contact->allow_campaign,
            'email_opted_out' => (bool) $contact->email_opted_out,
            'is_blocked' => (bool) $contact->is_blocked,
        ] : null;
        if ($contactData && $withContactDetail) {
            $contactData['attributes'] = collect($contact->getAttribute('attributes') ?? [])->map(fn ($v, $k) => ['key' => $k, 'label' => $k, 'value' => $v])->values()->all();
            $contactData['tags'] = $contact->tags()->pluck('name')->all();
            $contactData['created_at'] = $contact->created_at?->toIso8601String();
        }

        $visitor = $withContactDetail && $c->isWebchat() ? ChatWidgetVisitor::with('widget:id,name')->where('contact_id', $c->contact_id)->latest('last_seen_at')->first() : null;

        return [
            'id' => $c->id,
            'contact_id' => $c->contact_id,
            'contact' => $contactData,
            'web_visitor' => $visitor ? ['widget_name' => $visitor->widget?->name, 'page_url' => $visitor->page_url, 'last_seen_at' => $visitor->last_seen_at?->toIso8601String()] : null,
            'channel' => $c->channel,
            'status' => $contact?->is_blocked ? 'blocked' : $c->status,
            'raw_status' => $c->status,
            'folder' => $c->assignee_id ? 'assigned' : 'unassigned',
            'assignee_id' => $c->assignee_id,
            'assignee_name' => $c->assignee?->name,
            'team_id' => $c->team_id,
            'teams' => $c->teams->map(fn (Team $t) => ['id' => $t->id, 'name' => $t->name])->values()->all(),
            'is_bot_active' => (bool) $c->is_bot_active,
            'ai_agent_active' => (bool) $c->ai_agent_active,
            'ai_chatbot_id' => $c->ai_chatbot_id,
            'is_favorite' => (bool) $c->is_favorite,
            'is_pinned' => (bool) $pinned,
            'is_expired' => $windowState !== 'open',
            'expired_at' => $windowState === 'expired' ? $c->window_expires_at?->toIso8601String() : null,
            'window_state' => $windowState,
            'window_expires_at' => $c->window_expires_at?->toIso8601String(),
            'last_inbound_at' => $c->last_inbound_at?->toIso8601String(),
            'unread_count' => (int) $c->unread_count,
            'last_message' => $last ? [
                'id' => $last->id,
                'text' => $last->type === 'template' ? ($last->payload['template']['body'] ?? $last->text) : $last->text,
                'preview' => MessageFormatter::preview($last->type, $last->text),
                'type' => $last->type,
                'direction' => $last->direction === 'inbound' ? 'in' : 'out',
                'created_at' => $last->created_at?->toIso8601String(),
                'status' => $last->direction === 'inbound' ? null : ($last->status === 'pending' ? 'queued' : $last->status),
            ] : null,
            'tags' => $c->tags->pluck('name')->values()->all(),
            'assigned_at' => $c->assigned_at?->toIso8601String(),
            'resolved_at' => $c->resolved_at?->toIso8601String(),
            'created_at' => $c->created_at?->toIso8601String(),
            'updated_at' => $c->updated_at?->toIso8601String(),
        ];
    }

    // ── Writes ───────────────────────────────────────────────────────────────

    public function patch(Conversation $c, array $fields, ?User $actor): Conversation
    {
        $updates = array_intersect_key($fields, array_flip(['status', 'is_favorite', 'is_bot_active', 'ai_agent_active']));
        $previousStatus = $c->status;
        if (($updates['is_bot_active'] ?? null) === true) {
            $updates['assignee_id'] = null;
        }
        if (isset($updates['status']) && $updates['status'] !== $c->status) {
            if ($updates['status'] === 'solved') {
                $updates['resolved_at'] = now();
                $updates['resolved_by'] = $actor?->id;
            } elseif ($c->status === 'solved') {
                $updates['resolved_at'] = null;
                $updates['resolved_by'] = null;
            }
        }
        $c->update($updates);
        if (isset($updates['status']) && $updates['status'] !== $previousStatus) {
            $this->logActivity($c, 'status', ['from' => $previousStatus, 'to' => $updates['status']], $actor?->id, $actor?->name ?? 'system');
        }
        if (array_key_exists('assignee_id', $updates)) {
            ConversationAssigned::dispatch($c);
        }
        $this->broadcast($c);

        return $c;
    }

    /**
     * Assigns to an agent, to the bot, and/or routes to teams. Writes an activity line, notifies the new
     * assignee / team members and dispatches ConversationAssigned.
     */
    public function assign(Conversation $c, ?string $assigneeId, ?array $teamIds, ?bool $isBot, ?User $actor): Conversation
    {
        if ($assigneeId) {
            $member = BusinessUser::where('business_id', $c->business_id)->where('user_id', $assigneeId)
                ->where('is_active', true)->whereNotNull('accepted_at')->exists();
            if (! $member) {
                throw ValidationException::withMessages(['assignee_id' => 'The selected agent is not an active member of this business.']);
            }
            if (! app(ChannelAccess::class)->filterUsers($c, [$assigneeId])) {
                throw ValidationException::withMessages(['assignee_id' => 'This teammate can\'t open '.(Conversation::CHANNELS[$c->channel ?? Conversation::WHATSAPP] ?? 'these').' chats. Give them this channel in Settings, Members first.']);
            }
        }

        $fromLabel = $this->ownerLabel($c);
        $previousAssignee = $c->assignee_id;
        $previousTeam = $c->team_id;

        $updates = ['assigned_at' => now()];
        if ($isBot === true) {
            $updates += ['is_bot_active' => true, 'assignee_id' => null];
        } else {
            $updates['assignee_id'] = $assigneeId;
            if ($isBot === false || $assigneeId) {
                $updates['is_bot_active'] = false;
            }
            if ($assigneeId) {
                $updates['ai_agent_active'] = false; // a person has the chat now
            }
        }

        if ($teamIds !== null) {
            $valid = $this->syncTeams($c, $teamIds);
            $updates['team_id'] = $valid[0] ?? null;
        }

        $c->update($updates);
        $c->refresh();

        $toLabel = $this->ownerLabel($c);
        if ($toLabel !== $fromLabel) {
            $this->logActivity($c, 'assign', ['from' => $fromLabel, 'to' => $toLabel], $actor?->id, $actor?->name ?? 'system');
        }

        $this->notifyAssignment($c, $previousAssignee, $previousTeam, $actor);
        ConversationAssigned::dispatch($c);
        $this->broadcast($c);

        return $c;
    }

    /** Reassigns every conversation owned by a member to the bot (member removed / lost inbox access). */
    public function reassignUserConversationsToBot(string $userId, ?User $actor): int
    {
        $count = 0;
        Conversation::where('assignee_id', $userId)->get()->each(function (Conversation $c) use ($actor, &$count) {
            $this->assign($c, null, null, true, $actor);
            $count++;
        });

        return $count;
    }

    /** The sender of a manual reply takes the chat over (ends bot ownership). */
    public function claimForSender(Conversation $c, User $user): void
    {
        if (! $c->is_bot_active && ! $c->ai_agent_active && $c->assignee_id === $user->id) {
            return;
        }
        $this->assign($c, $user->id, null, false, $user);
    }

    public function markRead(Conversation $c, ?string $upToMessageId): array
    {
        $query = Message::where('conversation_id', $c->id)->where('direction', 'inbound')->where('status', '!=', 'read');
        if ($upToMessageId) {
            $ref = Message::where('conversation_id', $c->id)->where('id', $upToMessageId)->first();
            if (! $ref) {
                throw ValidationException::withMessages(['up_to_message_id' => 'Message not found in this conversation.']);
            }
            $query->where('created_at', '<=', $ref->created_at);
        }
        $query->update(['status' => 'read']);
        $c->update(['unread_count' => 0]);
        $this->notifications->markConversationRead($c->id);
        $this->broadcast($c, ['id' => $c->id, 'unread_count' => 0]);

        return ['unread_count' => 0];
    }

    public function markUnread(Conversation $c): array
    {
        if ($c->unread_count < 1) {
            $c->update(['unread_count' => 1]);
        }
        $this->broadcast($c, ['id' => $c->id, 'unread_count' => (int) $c->unread_count]);

        return ['unread_count' => (int) $c->unread_count];
    }

    /** Replaces tags by name (tags are created in the tag library on first use). */
    public function replaceTags(Conversation $c, array $names, ?User $actor): Conversation
    {
        $ids = collect($names)->map(fn ($n) => trim((string) $n))->filter()->unique()
            ->map(fn ($name) => Tag::firstOrCreate(['name' => mb_substr($name, 0, 100)], ['created_by' => $actor?->id])->id)
            ->all();
        $c->tags()->sync($ids);
        $c->unsetRelation('tags');
        $this->broadcast($c);

        return $c;
    }

    public function removeTag(Conversation $c, string $tag): Conversation
    {
        $ids = Tag::where('name', $tag)->orWhere('id', $tag)->pluck('id');
        $c->tags()->detach($ids);
        $c->unsetRelation('tags');
        $this->broadcast($c);

        return $c;
    }

    public function pin(Conversation $c, User $user): void
    {
        ConversationPin::firstOrCreate(['conversation_id' => $c->id, 'user_id' => $user->id], ['pinned_at' => now()]);
    }

    public function unpin(Conversation $c, User $user): void
    {
        ConversationPin::where('conversation_id', $c->id)->where('user_id', $user->id)->delete();
    }

    /**
     * Takes a chat out of the inbox. Its row stays (calls and reports point at it), any running bot stops, and if the
     * customer writes again it opens as a new, empty chat.
     */
    public function delete(Conversation $c, User $actor): void
    {
        app(BotEngine::class)->endActiveSession($c);
        $c->refresh()->forceFill([
            'status' => 'solved', // not counted as open anywhere
            'assignee_id' => null, 'team_id' => null, 'is_bot_active' => false, 'ai_agent_active' => false, 'ai_chatbot_id' => null, 'is_favorite' => false,
            'unread_count' => 0, 'last_message_at' => null, 'last_message_preview' => null, 'ai_summary' => null, 'ai_summary_generated_at' => null, 'ai_summary_message_count' => 0,
            'history_from' => now(), 'deleted_by' => $actor->id,
        ])->save();
        $c->teams()->detach();
        $c->tags()->detach();
        $c->pins()->delete();
        $this->notifications->markConversationRead($c->id);
        $c->delete();
        $this->broadcast($c, ['id' => $c->id, 'deleted' => true]);
    }

    /** Blocks/unblocks the contact on WhatsApp (when connected) and locally. */
    public function setBlocked(Conversation $c, bool $blocked): Conversation
    {
        $contact = $c->contact;
        if ($contact->wa_id) {
            $this->setMetaBlockState(Business::findOrFail($c->business_id), $contact->wa_id, $blocked);
        }
        $contact->update(['is_blocked' => $blocked]);
        $this->broadcast($c);

        return $c;
    }

    public function setMetaBlockState(Business $business, string $waId, bool $blocked): void
    {
        if (! $business->phone_number_id || ! $business->access_token) {
            return; // not connected: local block only
        }
        $response = $this->cloud->graph($business, $blocked ? 'POST' : 'DELETE', $business->phone_number_id.'/block_users', [
            'messaging_product' => 'whatsapp',
            'block_users' => [['user' => Phone::digits($waId)]],
        ]);
        $failed = $response['block_users']['failed_users'][0] ?? null;
        if ($failed) {
            $error = $failed['errors'][0] ?? [];
            throw new WhatsAppException($error['error_data']['details'] ?? $error['message'] ?? 'WhatsApp could not '.($blocked ? 'block' : 'unblock').' this contact.', $error['code'] ?? null);
        }
    }

    /** Plain-text chat export. @return array{0: string, 1: string} [filename, content] */
    public function transcript(Conversation $c, User $viewer): array
    {
        $contact = $c->contact;
        $mask = $this->shouldMaskPhones($viewer, true);
        $phone = $contact->plusNumber($mask);
        $contactName = trim((string) $contact->name) ?: ($phone ?? $contact->label());
        $businessName = trim((string) Business::find($c->business_id)?->name) ?: 'Agent';
        $tz = Business::find($c->business_id)?->timezone ?: config('app.timezone');
        $fmt = fn ($d) => Carbon::parse($d)->timezone($tz)->format('Y-m-d, h:i A');

        $lines = [];
        $count = 0;
        Message::visibleIn($c)->orderBy('created_at')->chunk(500, function ($rows) use (&$lines, &$count, $fmt, $contactName, $businessName) {
            foreach ($rows as $m) {
                $count++;
                $sender = $m->direction === 'outbound' ? $businessName : $contactName;
                $body = trim((string) $m->text) !== '' ? preg_replace('/\r?\n/', ' ', $m->text) : '['.$m->type.']';
                if (str_starts_with((string) $m->text, '[call:')) {
                    $body = '[call]';
                }
                $lines[] = '['.$fmt($m->created_at).'] '.$sender.': '.$body;
            }
        });

        $header = ['Chat with '.$contactName.($phone ? " ({$phone})" : ''), 'Exported: '.$fmt(now()), "Total messages: {$count}", str_repeat('-', 48), ''];
        $safe = trim(preg_replace('/[^a-z0-9]+/i', '-', strtolower($contactName)), '-') ?: 'chat';

        return ["chat-{$safe}-".now()->format('Ymd').'.txt', implode("\n", array_merge($header, $lines))];
    }

    public function broadcast(Conversation $c, ?array $partial = null): void
    {
        Realtime::emit(new ConversationUpdated($c->business_id, $partial ?? $this->format($c->fresh() ?? $c)));
    }

    /** Masking applies to restricted roles when the business turned it on (optionally sparing the team inbox). */
    public function shouldMaskPhones(User $user, bool $teamInboxContext = false): bool
    {
        $business = Business::find(Tenant::id());
        if (! $business?->phone_masking_enabled) {
            return false;
        }
        if ($teamInboxContext && $business->phone_masking_except_team_inbox) {
            return false;
        }

        return ! array_intersect($user->roles(), Role::superRoles());
    }

    private function ownerLabel(Conversation $c): string
    {
        if ($c->is_bot_active) {
            return 'Bot';
        }
        if ($c->assignee_id) {
            $u = User::find($c->assignee_id);

            return $u?->name ?: ($u?->email ?: 'a user');
        }

        return 'Unassigned';
    }

    /** @return string[] valid team ids, in request order */
    private function syncTeams(Conversation $c, array $teamIds): array
    {
        $requested = array_values(array_unique(array_filter($teamIds)));
        $valid = $requested ? Team::whereIn('id', $requested)->pluck('id')->all() : [];
        $valid = array_values(array_filter($requested, fn ($id) => in_array($id, $valid, true)));

        DB::transaction(function () use ($c, $valid) {
            ConversationTeam::where('conversation_id', $c->id)->delete();
            foreach ($valid as $teamId) {
                ConversationTeam::create(['conversation_id' => $c->id, 'team_id' => $teamId, 'business_id' => $c->business_id]);
            }
        });
        $c->unsetRelation('teams');

        return $valid;
    }

    private function seedDefaultTeam(Conversation $c): void
    {
        $team = Team::where('is_default', true)->first();
        if ($team) {
            ConversationTeam::create(['conversation_id' => $c->id, 'team_id' => $team->id, 'business_id' => $c->business_id]);
            $c->update(['team_id' => $team->id]);
        }
    }

    private function notifyAssignment(Conversation $c, ?string $previousAssignee, ?string $previousTeam, ?User $actor): void
    {
        $told = [];
        $data = ['conversation_id' => $c->id, 'link' => '/inbox?c='.$c->id];
        if ($c->assignee_id && $c->assignee_id !== $previousAssignee) {
            $told[] = $c->assignee_id;
            if ($c->assignee_id !== $actor?->id) {
                $this->notifications->notify($c->business_id, [$c->assignee_id], 'conversation', 'Chat assigned to you',
                    'You have been assigned a conversation.', $data + ['event' => 'assigned_agent']);
            }
        }
        if ($c->team_id && $c->team_id !== $previousTeam) {
            $members = Team::find($c->team_id)?->users()->pluck('users.id')->all() ?? [];
            $members = app(ChannelAccess::class)->filterUsers($c, array_values(array_diff($members, array_filter([$actor?->id, ...$told]))));
            if ($members) {
                $this->notifications->notify($c->business_id, $members, 'conversation', 'Chat assigned to your team',
                    'A conversation was assigned to your team.', $data + ['event' => 'assigned_team']);
            }
        }
    }
}
