<?php

namespace App\Http\Controllers\Api\V1\PublicApi;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Team;
use App\Services\Connectors\DomainEvents;
use App\Support\ApiResponse;
use App\Support\Tenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/** /public/conversations — scopes conversations:read / :write / :assign. */
class PublicConversationController extends PublicApiController
{
    private const PIN_USER_ERROR = 'user_id must be an active administrator or operator in this account. Use GET /operators for the ids you can pin for.';

    /** Public status names (reference) ⇄ ours: solved ⇄ resolved. */
    private static function toInternalStatus(string $s): string
    {
        return $s === 'solved' ? 'resolved' : $s;
    }

    private static function contactShape(?Contact $c): ?array
    {
        return $c ? [
            'id' => $c->id, 'name' => $c->name, 'phone' => $c->wa_id, 'country_code' => $c->country_code,
            'contact_no' => $c->phone, 'source' => $c->source, 'is_blocked' => (bool) $c->is_blocked,
            'created_at' => $c->created_at, 'updated_at' => $c->updated_at,
        ] : null;
    }

    private static function teamIds(Conversation $c): array
    {
        $ids = Schema::hasTable('conversation_teams')
            ? DB::table('conversation_teams')->where('conversation_id', $c->id)->pluck('team_id')->all() : [];
        if ($c->team_id && ! in_array($c->team_id, $ids, true)) {
            array_unshift($ids, $c->team_id);
        }

        return array_values($ids);
    }

    private static function pinnedIds(?string $userId, array $conversationIds): array
    {
        if (! $userId || ! $conversationIds || ! Schema::hasTable('conversation_pins')) {
            return [];
        }

        return DB::table('conversation_pins')->where('user_id', $userId)->whereIn('conversation_id', $conversationIds)
            ->pluck('conversation_id')->all();
    }

    public static function format(Conversation $c, bool $pinned = false): array
    {
        $last = Message::query()->where('conversation_id', $c->id)->orderByDesc('created_at')
            ->first(['id', 'text', 'type', 'direction', 'status', 'created_at']);
        $expired = ! $c->isWindowOpen();

        return [
            'id' => $c->id,
            'contact_id' => $c->contact_id,
            'channel' => $c->channel,
            'status' => $c->status === 'resolved' ? 'solved' : $c->status,
            'assignee_id' => $c->assignee_id,
            'assignee' => $c->assignee ? ['id' => $c->assignee->id, 'name' => $c->assignee->name] : null,
            'team_id' => $c->team_id,
            'team_ids' => self::teamIds($c),
            'tags' => $c->tags->pluck('name')->values(),
            'is_bot_active' => (bool) $c->is_bot_active,
            'ai_agent_active' => (bool) $c->ai_agent_active,
            'is_favorite' => (bool) $c->is_favorite,
            'is_pinned' => $pinned,
            'unread_count' => (int) $c->unread_count,
            'is_expired' => $expired,
            'window_state' => ! $expired ? 'open' : ($c->last_inbound_at ? 'expired' : 'awaiting_reply'),
            'window_expires_at' => $c->window_expires_at,
            'last_inbound_at' => $c->last_inbound_at,
            'last_message_at' => $c->last_message_at,
            'last_message' => $last?->toArray(),
            'assigned_at' => $c->assigned_at,
            'resolved_at' => $c->resolved_at,
            'contact' => self::contactShape($c->contact),
            'created_at' => $c->created_at,
            'updated_at' => $c->updated_at,
        ];
    }

    private function find(string $id): ?Conversation
    {
        return Str::isUuid($id) ? Conversation::query()->with(['contact', 'assignee:id,name', 'tags'])->find($id) : null;
    }

    private function pinUser(Request $request): array
    {
        $userId = $request->query('user_id');
        if ($userId && ! PublicOperatorController::isAssignable((string) $userId)) {
            return [false, null];
        }

        return [true, $userId ?: null];
    }

    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'status' => ['nullable', 'in:open,pending,solved,resolved,closed,blocked'],
            'unread_only' => ['nullable', 'in:true,false,1,0'],
            'is_expired' => ['nullable', 'in:true,false,1,0'],
            'window_state' => ['nullable', 'in:open,expired,awaiting_reply'],
            'from_date' => ['nullable', 'date'], 'to_date' => ['nullable', 'date'],
        ]);
        [$ok, $pinUserId] = $this->pinUser($request);
        if (! $ok) {
            return ApiResponse::error(self::PIN_USER_ERROR, 400);
        }

        $q = Conversation::query()->with(['contact', 'assignee:id,name', 'tags']);
        if ($status = $request->query('status')) {
            $status === 'blocked'
                ? $q->whereHas('contact', fn (Builder $c) => $c->where('is_blocked', true))
                : $q->where('status', self::toInternalStatus($status));
        }
        foreach (['assignee_id', 'team_id', 'contact_id'] as $f) {
            if ($request->filled($f)) {
                $q->where($f, $request->query($f));
            }
        }
        if (self::boolParam($request->query('unread_only')) === true) {
            $q->where('unread_count', '>', 0);
        }
        $expired = self::boolParam($request->query('is_expired'));
        $state = $request->query('window_state');
        if ($state === 'open' || $expired === false) {
            $q->where('window_expires_at', '>', now());
        } elseif ($state === 'expired' || $state === 'awaiting_reply' || $expired === true) {
            $q->where(fn ($w) => $w->whereNull('window_expires_at')->orWhere('window_expires_at', '<=', now()));
            if ($state === 'expired') {
                $q->whereNotNull('last_inbound_at');
            } elseif ($state === 'awaiting_reply') {
                $q->whereNull('last_inbound_at');
            }
        }
        if ($request->filled('from_date')) {
            $q->where('created_at', '>=', Carbon::parse($request->query('from_date')));
        }
        if ($request->filled('to_date')) {
            $q->where('created_at', '<=', Carbon::parse($request->query('to_date')));
        }
        if ($search = trim((string) $request->query('search', ''))) {
            Str::isUuid($search) ? $q->whereKey($search)
                : $q->whereHas('contact', fn (Builder $c) => $c->where('name', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%")->orWhere('wa_id', 'like', "%{$search}%"));
        }

        $page = $q->orderByDesc('updated_at')->paginate($this->perPage($request));
        $pinned = self::pinnedIds($pinUserId, collect($page->items())->pluck('id')->all());

        return ApiResponse::paginated($page, 'Conversations fetched successfully.',
            fn (Conversation $c) => self::format($c, in_array($c->id, $pinned, true)));
    }

    public function show(Request $request, string $id): JsonResponse
    {
        [$ok, $pinUserId] = $this->pinUser($request);
        if (! $ok) {
            return ApiResponse::error(self::PIN_USER_ERROR, 400);
        }
        $c = $this->find($id);
        if (! $c) {
            return ApiResponse::error('Conversation not found.', 404);
        }

        return ApiResponse::success([
            'conversation' => self::format($c, (bool) self::pinnedIds($pinUserId, [$c->id])),
            'contact' => self::contactShape($c->contact),
        ], 'Conversation fetched successfully.');
    }

    /** Plain-text transcript ({ content, filename }). */
    public function transcript(string $id): JsonResponse
    {
        $c = $this->find($id);
        if (! $c) {
            return ApiResponse::error('Conversation not found.', 404);
        }
        $name = $c->contact?->name ?: ('+'.$c->contact?->wa_id);
        $lines = ["Conversation with {$name} (+{$c->contact?->wa_id})", 'Exported: '.now()->toDateTimeString().' UTC', str_repeat('-', 40)];
        Message::query()->where('conversation_id', $c->id)->orderBy('created_at')
            ->chunk(500, function ($messages) use (&$lines, $name) {
                foreach ($messages as $m) {
                    $who = $m->direction === 'inbound' ? $name : match ($m->sender_type) {
                        'bot' => 'Bot', 'ai' => 'AI Agent', 'campaign' => 'Campaign', 'system' => 'System', 'api' => 'API', default => 'Agent',
                    };
                    $body = trim((string) $m->text) !== '' ? $m->text : '['.$m->type.']';
                    $lines[] = '['.$m->created_at?->format('Y-m-d H:i').'] '.$who.': '.$body;
                }
            });

        return ApiResponse::success([
            'content' => implode("\n", $lines),
            'filename' => 'conversation-'.Str::slug((string) $name ?: 'contact').'-'.now()->format('Ymd-His').'.txt',
        ], 'Transcript fetched successfully.');
    }

    private function validateTeams(Conversation $c, ?string $teamId, ?array $teamIds): ?string
    {
        $attached = self::teamIds($c);
        $ids = $teamIds ?? ($teamId !== null ? [$teamId] : []);
        foreach (array_unique(array_filter($ids)) as $tid) {
            if (! in_array($tid, $attached, true) && ! (Str::isUuid($tid) && Team::query()->whereKey($tid)->exists())) {
                return $teamIds !== null
                    ? "team_ids contains \"{$tid}\", which does not belong to this account."
                    : 'team_id does not belong to this account.';
            }
        }

        return null;
    }

    /** Applies the team set: conversations.team_id = first team, conversation_teams = full set. */
    private function applyTeams(Conversation $c, array $teamIds): void
    {
        $teamIds = array_values(array_unique(array_filter($teamIds)));
        $c->team_id = $teamIds[0] ?? null;
        if (Schema::hasTable('conversation_teams')) {
            DB::table('conversation_teams')->where('conversation_id', $c->id)->whereNotIn('team_id', $teamIds)->delete();
            $existing = DB::table('conversation_teams')->where('conversation_id', $c->id)->pluck('team_id')->all();
            foreach (array_diff($teamIds, $existing) as $tid) {
                DB::table('conversation_teams')->insert(['id' => (string) Str::uuid(), 'business_id' => $c->business_id,
                    'conversation_id' => $c->id, 'team_id' => $tid, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $data = $request->validate([
            'status' => ['sometimes', 'in:open,pending,solved'],
            'team_id' => ['sometimes', 'nullable', 'string'],
            'team_ids' => ['sometimes', 'array', 'max:50'], 'team_ids.*' => ['string'],
            'is_favorite' => ['sometimes', 'boolean'],
            'is_bot_active' => ['sometimes', 'boolean'],
        ]);
        [$ok, $pinUserId] = $this->pinUser($request);
        if (! $ok) {
            return ApiResponse::error(self::PIN_USER_ERROR, 400);
        }
        $c = $this->find($id);
        if (! $c) {
            return ApiResponse::error('Conversation not found.', 404);
        }
        if (array_key_exists('team_id', $data) || array_key_exists('team_ids', $data)) {
            if ($err = $this->validateTeams($c, $data['team_id'] ?? null, $data['team_ids'] ?? null)) {
                return ApiResponse::error($err, 400);
            }
        }

        DB::transaction(function () use ($c, $data) {
            if (isset($data['status'])) {
                $status = self::toInternalStatus($data['status']);
                if ($status !== $c->status) {
                    $c->status = $status;
                    $c->resolved_at = $status === 'resolved' ? now() : null;
                    $c->resolved_by = null;
                }
            }
            if (array_key_exists('is_favorite', $data)) {
                $c->is_favorite = $data['is_favorite'];
            }
            if (array_key_exists('team_ids', $data)) {
                $this->applyTeams($c, $data['team_ids']);
            } elseif (array_key_exists('team_id', $data)) {
                $this->applyTeams($c, $data['team_id'] ? [$data['team_id']] : []);
            }
            if (array_key_exists('is_bot_active', $data)) {
                $c->is_bot_active = $data['is_bot_active'];
                if ($data['is_bot_active']) {
                    $c->assignee_id = null; // a chatbot and a human owner are mutually exclusive
                }
            }
            $c->save();
        });

        $c = $this->find($id);

        return ApiResponse::success(self::format($c, (bool) self::pinnedIds($pinUserId, [$c->id])), 'Conversation updated successfully.');
    }

    public function markRead(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['up_to_message_id' => ['nullable', 'string']]);
        $c = $this->find($id);
        if (! $c) {
            return ApiResponse::error('Conversation not found.', 404);
        }
        if (! empty($data['up_to_message_id'])
            && ! Message::query()->where('conversation_id', $c->id)->whereKey($data['up_to_message_id'])->exists()) {
            return ApiResponse::error('Message not found in this conversation.', 404);
        }
        $c->forceFill(['unread_count' => 0])->save();

        return ApiResponse::success(['conversation_id' => $c->id, 'unread_count' => 0], 'Conversation marked as read.');
    }

    public function pin(Request $request, string $id): JsonResponse
    {
        return $this->setPinned($request, $id, true);
    }

    public function unpin(Request $request, string $id): JsonResponse
    {
        return $this->setPinned($request, $id, false);
    }

    private function setPinned(Request $request, string $id, bool $pinned): JsonResponse
    {
        $data = $request->validate(['user_id' => ['required', 'string']]);
        $c = $this->find($id);
        if (! $c) {
            return ApiResponse::error('Conversation not found.', 404);
        }
        if (! PublicOperatorController::isAssignable($data['user_id'])) {
            return ApiResponse::error(self::PIN_USER_ERROR, 400);
        }
        if (! Schema::hasTable('conversation_pins')) {
            return ApiResponse::error('Conversation pins are not available.', 501);
        }
        $where = ['conversation_id' => $c->id, 'user_id' => $data['user_id']];
        if ($pinned) {
            if (! DB::table('conversation_pins')->where($where)->exists()) {
                DB::table('conversation_pins')->insert($where + ['id' => (string) Str::uuid(), 'business_id' => Tenant::idOrFail(),
                    'pinned_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
            }
        } else {
            DB::table('conversation_pins')->where($where)->delete();
        }
        $verb = $pinned ? 'pin' : 'unpin';

        return ApiResponse::success(['conversation_id' => $c->id, 'user_id' => $data['user_id'], 'is_pinned' => $pinned],
            "Conversation {$verb}ned.");
    }

    /** Full replace of assignee + teams. A human assignee takes the bot off; no assignee hands the chat to the bot. */
    public function assign(Request $request, string $id): JsonResponse
    {
        $data = $request->validate([
            'assignee_id' => ['nullable', 'string'],
            'team_id' => ['nullable', 'string'],
            'team_ids' => ['sometimes', 'array', 'max:50'], 'team_ids.*' => ['string'],
        ]);
        [$ok, $pinUserId] = $this->pinUser($request);
        if (! $ok) {
            return ApiResponse::error(self::PIN_USER_ERROR, 400);
        }
        $c = $this->find($id);
        if (! $c) {
            return ApiResponse::error('Conversation not found.', 404);
        }
        $assigneeId = $data['assignee_id'] ?? null;
        if ($assigneeId !== null && ! PublicOperatorController::isAssignable($assigneeId)) {
            return ApiResponse::error('assignee_id must be an active administrator or operator in this account. Use GET /operators for the ids you can assign.', 400);
        }
        $teamIds = $data['team_ids'] ?? (! empty($data['team_id']) ? [$data['team_id']] : []);
        if ($err = $this->validateTeams($c, $data['team_id'] ?? null, $data['team_ids'] ?? null)) {
            return ApiResponse::error($err, 400);
        }

        DB::transaction(function () use ($c, $assigneeId, $teamIds) {
            $changed = $c->assignee_id !== $assigneeId;
            $c->assignee_id = $assigneeId;
            $c->is_bot_active = $assigneeId === null;
            if ($changed) {
                $c->assigned_at = $assigneeId ? now() : null;
            }
            $this->applyTeams($c, $teamIds);
            $c->save();
        });

        $c = $this->find($id);
        DomainEvents::conversationAssigned($c);

        return ApiResponse::success(self::format($c, (bool) self::pinnedIds($pinUserId, [$c->id])), 'Conversation assigned successfully.');
    }
}
