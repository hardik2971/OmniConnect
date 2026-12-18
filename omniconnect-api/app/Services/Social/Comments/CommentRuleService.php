<?php

namespace App\Services\Social\Comments;

use App\Models\AiChatbot;
use App\Models\BotFlow;
use App\Models\ChannelConnection;
use App\Models\CommentEvent;
use App\Models\CommentRule;
use App\Models\Conversation;
use App\Models\User;
use App\Services\AI\ClaudeClient;
use App\Services\Channels\MetaPageDriver;
use App\Services\Connectors\OAuthAccountService;
use Illuminate\Validation\ValidationException;

/** Automations, Comment to DM: the rules, the Pages and accounts they listen on, and what happened. */
class CommentRuleService
{
    public function __construct(private CommentGraph $graph, private OAuthAccountService $accounts) {}

    /** @return list<array> */
    public function list(array $q): array
    {
        $search = trim((string) ($q['search'] ?? ''));

        return CommentRule::query()->with('connection')
            ->when(in_array($q['channel'] ?? null, ['facebook', 'instagram'], true), fn ($x) => $x->whereIn('channel', [$q['channel'], 'both']))
            ->when(in_array($q['status'] ?? null, ['active', 'paused'], true), fn ($x) => $x->where('is_active', $q['status'] === 'active'))
            ->when($search !== '', fn ($x) => $x->where(fn ($w) => $w->where('name', 'like', '%'.addcslashes($search, '%_\\').'%')
                ->orWhere('keywords', 'like', '%'.addcslashes($search, '%_\\').'%')))
            ->orderByDesc('created_at')->get()->map(fn ($r) => $this->format($r))->all();
    }

    public function save(?CommentRule $rule, array $data, User $user): CommentRule
    {
        $this->check($data);
        $rule ??= new CommentRule(['created_by' => $user->id]);
        $keywords = array_values(array_unique(array_filter(array_map(fn ($k) => mb_substr(trim((string) $k), 0, 100), $data['keywords'] ?? []), fn ($k) => $k !== '')));
        $rule->fill([
            'name' => trim($data['name']), 'channel' => $data['channel'], 'channel_connection_id' => $data['channel_connection_id'] ?? null,
            'post_scope' => $data['post_scope'] ?? 'all',
            'posts' => ($data['post_scope'] ?? 'all') === 'selected' ? array_map(fn ($p) => array_intersect_key($p, array_flip(['id', 'caption', 'thumbnail_url', 'permalink'])), array_values($data['posts'] ?? [])) : null,
            'trigger_type' => $data['trigger_type'], 'keywords' => $keywords ?: null, 'match_type' => $data['match_type'] ?? 'contains',
            'intent' => $data['trigger_type'] === 'ai_intent' ? trim((string) ($data['intent'] ?? '')) : null,
            'like_comment' => (bool) ($data['like_comment'] ?? false), 'public_reply' => (bool) ($data['public_reply'] ?? false),
            'public_replies' => array_values(array_filter(array_map(fn ($t) => trim((string) $t), $data['public_replies'] ?? []), fn ($t) => $t !== '')) ?: null,
            'send_dm' => (bool) ($data['send_dm'] ?? false), 'dm_text' => isset($data['dm_text']) ? trim((string) $data['dm_text']) : null,
            'follow_up' => $data['follow_up'] ?? 'none',
            'bot_flow_id' => ($data['follow_up'] ?? 'none') === 'flow' ? $data['bot_flow_id'] : null,
            'ai_chatbot_id' => ($data['follow_up'] ?? 'none') === 'ai_agent' ? ($data['ai_chatbot_id'] ?? null) : null,
            'once_per_post' => (bool) ($data['once_per_post'] ?? true), 'cooldown_minutes' => (int) ($data['cooldown_minutes'] ?? 0),
            'is_active' => (bool) ($data['is_active'] ?? true),
        ])->save();

        return $rule->load('connection');
    }

    /** What validation rules alone can't say. */
    private function check(array $d): void
    {
        $errors = [];
        $fail = function (string $field, string $msg) use (&$errors) {
            $errors[$field] ??= $msg;
        };
        $connection = empty($d['channel_connection_id']) ? null : ChannelConnection::find($d['channel_connection_id']);
        if ($connection && $d['channel'] !== 'both' && CommentGraph::platform($connection) !== $d['channel']) {
            $fail('channel_connection_id', 'This account is not on '.ucfirst($d['channel']).'.');
        }
        if (($d['post_scope'] ?? 'all') === 'selected') {
            if (! $connection || $d['channel'] === 'both') {
                $fail('channel_connection_id', 'Choose one Page or Instagram account to pick its posts.');
            }
            if (empty($d['posts'])) {
                $fail('posts', 'Choose at least one post.');
            }
        }
        if ($d['trigger_type'] === 'keywords' && ! array_filter(array_map(fn ($k) => trim((string) $k), $d['keywords'] ?? []))) {
            $fail('keywords', 'Add at least one keyword.');
        }
        if ($d['trigger_type'] === 'ai_intent' && trim((string) ($d['intent'] ?? '')) === '') {
            $fail('intent', 'Describe what the comments you want to answer are about.');
        }
        $replies = array_filter(array_map(fn ($t) => trim((string) $t), $d['public_replies'] ?? []));
        if (! empty($d['public_reply']) && ! $replies) {
            $fail('public_replies', 'Add at least one public reply.');
        }
        if (! empty($d['send_dm']) && trim((string) ($d['dm_text'] ?? '')) === '') {
            $fail('dm_text', 'Write the private message.');
        }
        $likes = ! empty($d['like_comment']) && $d['channel'] !== 'instagram';
        if (! $likes && empty($d['public_reply']) && empty($d['send_dm'])) {
            $fail('send_dm', 'Choose at least one thing to do with a comment.');
        }
        $followUp = $d['follow_up'] ?? 'none';
        if ($followUp !== 'none' && empty($d['send_dm'])) {
            $fail('follow_up', 'A flow or AI agent can only start after a private message.');
        }
        if ($followUp === 'flow' && (empty($d['bot_flow_id']) || ! BotFlow::whereKey($d['bot_flow_id'])->exists())) {
            $fail('bot_flow_id', 'Choose a chatbot flow.');
        }
        if ($followUp === 'ai_agent' && ! empty($d['ai_chatbot_id']) && ! AiChatbot::whereKey($d['ai_chatbot_id'])->exists()) {
            $fail('ai_chatbot_id', 'Choose an AI agent.');
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }

    public function format(CommentRule $r): array
    {
        return [
            'id' => $r->id, 'name' => $r->name, 'channel' => $r->channel, 'channel_connection_id' => $r->channel_connection_id,
            'connection' => $r->connection ? ['id' => $r->connection->id, 'name' => $r->connection->name, 'platform' => CommentGraph::platform($r->connection),
                'connected' => $r->connection->status === ChannelConnection::CONNECTED] : null,
            'post_scope' => $r->post_scope, 'posts' => $r->posts ?? [],
            'trigger_type' => $r->trigger_type, 'keywords' => $r->keywords ?? [], 'match_type' => $r->match_type, 'intent' => $r->intent,
            'like_comment' => $r->like_comment, 'public_reply' => $r->public_reply, 'public_replies' => $r->public_replies ?? [],
            'send_dm' => $r->send_dm, 'dm_text' => $r->dm_text, 'follow_up' => $r->follow_up, 'bot_flow_id' => $r->bot_flow_id, 'ai_chatbot_id' => $r->ai_chatbot_id,
            'once_per_post' => $r->once_per_post, 'cooldown_minutes' => $r->cooldown_minutes, 'is_active' => $r->is_active,
            'stats' => ['hits' => $r->hits, 'replies_sent' => $r->replies_sent, 'replies_failed' => $r->replies_failed, 'dms_sent' => $r->dms_sent,
                'dms_failed' => $r->dms_failed, 'last_triggered_at' => $r->last_triggered_at?->toIso8601String()],
            'created_at' => $r->created_at?->toIso8601String(), 'updated_at' => $r->updated_at?->toIso8601String(),
        ];
    }

    /** Totals for the page header and the state of every Page and Instagram account. */
    public function overview(): array
    {
        $rules = CommentRule::query();

        return [
            'totals' => [
                'rules' => (clone $rules)->count(), 'active' => (clone $rules)->where('is_active', true)->count(),
                'comments' => CommentEvent::count(), 'answered' => CommentEvent::whereIn('status', [CommentEvent::DONE, CommentEvent::PARTIAL])->count(),
                'dms_sent' => (int) (clone $rules)->sum('dms_sent'), 'replies_sent' => (int) (clone $rules)->sum('replies_sent'),
            ],
            'channels' => $this->channels(),
            'facebook_connected' => $this->accounts->account(OAuthAccountService::META) !== null,
            'ai_available' => rescue(fn () => app(ClaudeClient::class)->isConfigured(), false, report: false),
        ];
    }

    /** @return list<array{id: string, platform: string, name: string, state: string, missing_permissions: ?list<string>, error: ?string}> */
    public function channels(): array
    {
        $granted = null;
        $connections = ChannelConnection::where('status', ChannelConnection::CONNECTED)->whereIn('type', [Conversation::MESSENGER, Conversation::INSTAGRAM])->orderBy('created_at')->get();
        if ($connections->isNotEmpty()) {
            $granted = $this->graph->grantedPermissions();
        }

        return $connections->map(fn (ChannelConnection $c) => $this->channel($c, $granted))->all();
    }

    public function channel(ChannelConnection $c, ?array $granted = null): array
    {
        $platform = CommentGraph::platform($c);
        $missing = $granted === null ? null : array_values(array_diff(CommentGraph::PERMISSIONS[$platform], $granted));
        $subscribed = $c->details['comments_subscribed'] ?? null;
        $error = $c->details['comments_error'] ?? null;
        $state = match (true) {
            $missing !== null && $missing !== [] => 'reconnect', // sign in to Facebook again and allow the new permissions
            $subscribed === false => 'reconnect',
            $subscribed === null => 'not_linked',                // connected before Comment to DM: link the Page again
            ! empty($error) => 'error',
            default => 'ready',
        };

        return ['id' => $c->id, 'platform' => $platform, 'name' => $c->name, 'username' => $c->details['username'] ?? null,
            'enabled' => $c->isEnabled(), 'state' => $state, 'missing_permissions' => $missing, 'error' => $error];
    }

    /** "Turn on comments" for a channel connected earlier, or after allowing the new permissions. */
    public function link(ChannelConnection $c): array
    {
        $this->graph->resubscribe($c, MetaPageDriver::messageFields());

        return $this->channel($c->fresh(), $this->graph->grantedPermissions());
    }

    public function posts(ChannelConnection $c): array
    {
        return $this->graph->recentPosts($c);
    }

    public function findPost(ChannelConnection $c, string $id): ?array
    {
        return $this->graph->findPost($c, $id);
    }

    public function formatEvent(CommentEvent $e): array
    {
        return [
            'id' => $e->id, 'platform' => $e->platform, 'rule' => $e->rule ? ['id' => $e->rule->id, 'name' => $e->rule->name] : null,
            'channel' => $e->connection ? ['id' => $e->connection->id, 'name' => $e->connection->name] : null,
            'comment_id' => $e->comment_id, 'post_id' => $e->post_id, 'author_name' => $e->author_name, 'text' => $e->text,
            'status' => $e->status, 'note' => $e->note, 'actions' => (object) ($e->actions ?? []),
            'conversation_id' => $e->conversation_id, 'follow_up_status' => $e->follow_up_status, 'created_at' => $e->created_at?->toIso8601String(),
        ];
    }
}
