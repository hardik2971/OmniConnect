<?php

namespace App\Services\Social\Comments;

use App\Events\Domain\ContactCreated;
use App\Events\Realtime\MessageCreated;
use App\Exceptions\AiProviderKeyException;
use App\Exceptions\WhatsAppException;
use App\Jobs\Social\ProcessCommentEvent;
use App\Models\ChannelConnection;
use App\Models\ChannelIdentity;
use App\Models\CommentEvent;
use App\Models\CommentRule;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Services\AI\AiProviderResolver;
use App\Services\AI\ClaudeClient;
use App\Services\Channels\Channels;
use App\Services\Contacts\ContactService;
use App\Services\Inbox\ConversationService;
use App\Services\Inbox\MessageFormatter;
use App\Services\Subscriptions\EntitlementService;
use App\Support\Realtime;
use App\Support\Tenant;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Comment to DM: a comment on a Facebook Page or Instagram post is matched against the workspace's rules; the first
 * rule that fits may like it, answer it in public and send the person a private message, which lands in the inbox.
 */
class CommentAutomationService
{
    public function __construct(
        private CommentGraph $graph,
        private ConversationService $conversations,
        private ContactService $contacts,
        private MessageFormatter $formatter,
    ) {}

    /**
     * Meta webhook (no workspace yet): one entry with "changes". Only workspaces with a rule switched on get a job,
     * so Pages linked before this feature keep costing nothing.
     */
    public static function route(string $type, array $entry): void
    {
        $c = ChannelConnection::withoutGlobalScopes()->where('type', $type)->where('external_id', (string) ($entry['id'] ?? ''))
            ->where('status', ChannelConnection::CONNECTED)->first();
        if (! $c || ! CommentRule::withoutGlobalScopes()->where('business_id', $c->business_id)->where('is_active', true)->exists()) {
            return;
        }
        foreach ($entry['changes'] ?? [] as $change) {
            if (is_array($change) && ($comment = self::comment($type, $change))) {
                ProcessCommentEvent::dispatch($c->business_id, $c->id, $comment);
            }
        }
    }

    /**
     * A new comment from one webhook change, or null for anything else (edits, removals, reactions, posts).
     *
     * @return ?array{id: string, post_id: ?string, parent_id: ?string, from: string, name: ?string, text: string}
     */
    public static function comment(string $type, array $change): ?array
    {
        $v = (array) ($change['value'] ?? []);
        if ($type === Conversation::MESSENGER) {
            if (($change['field'] ?? '') !== 'feed' || ($v['item'] ?? '') !== 'comment' || ($v['verb'] ?? '') !== 'add') {
                return null;
            }
            $c = ['id' => $v['comment_id'] ?? '', 'post_id' => $v['post_id'] ?? null, 'parent_id' => $v['parent_id'] ?? null,
                'from' => $v['from']['id'] ?? '', 'name' => $v['from']['name'] ?? null, 'text' => $v['message'] ?? ''];
        } elseif ($type === Conversation::INSTAGRAM && in_array($change['field'] ?? '', ['comments', 'live_comments'], true)) {
            // Facebook Login payloads name the comment "comment_id"; Instagram Login ones name it "id".
            $c = ['id' => $v['comment_id'] ?? $v['id'] ?? '', 'post_id' => $v['media']['id'] ?? null, 'parent_id' => $v['parent_id'] ?? null,
                'from' => $v['from']['id'] ?? '', 'name' => $v['from']['username'] ?? null, 'text' => $v['text'] ?? ''];
        } else {
            return null;
        }
        $c = array_map(fn ($x) => is_scalar($x) ? (string) $x : null, $c);

        return ($c['id'] ?? '') === '' || ($c['from'] ?? '') === '' ? null : $c + ['text' => ''];
    }

    /** Runs in the workspace of $c. */
    public function handle(ChannelConnection $c, array $comment): void
    {
        // Our own replies come back as comments of the Page or Instagram account itself.
        if (in_array($comment['from'], [$c->external_id, $c->secret('page_id')], true) || Cache::has(self::ownKey($comment['id']))) {
            return;
        }
        // Switched off: comments are not answered, exactly like messages.
        if (! $c->isEnabled()) {
            return;
        }
        Cache::lock('comment-dm:'.$c->business_id.':'.$comment['id'], 120)->get(function () use ($c, $comment) {
            if (CommentEvent::where('comment_id', $comment['id'])->exists()) {
                return; // Meta delivers again when it thinks a delivery was lost
            }
            $event = new CommentEvent(['channel_connection_id' => $c->id, 'platform' => CommentGraph::platform($c), 'comment_id' => mb_substr($comment['id'], 0, 120),
                'post_id' => $comment['post_id'] ? mb_substr($comment['post_id'], 0, 120) : null, 'parent_id' => $comment['parent_id'] ? mb_substr($comment['parent_id'], 0, 120) : null,
                'author_id' => mb_substr($comment['from'], 0, 120), 'author_name' => $comment['name'] ? mb_substr($comment['name'], 0, 150) : null,
                'text' => mb_substr($comment['text'], 0, 5000)]);
            [$rule, $note] = $this->match($c, $comment);
            if (! $rule) {
                $event->fill(['status' => CommentEvent::NO_MATCH, 'note' => $note])->save();

                return;
            }
            $event->comment_rule_id = $rule->id;
            if ($why = $this->repeat($rule, $comment)) {
                $event->fill(['status' => CommentEvent::SKIPPED, 'note' => $why])->save();

                return;
            }
            $event->fill(['status' => CommentEvent::DONE])->save(); // taken: a second delivery now sees it
            $this->act($c, $rule, $event, $comment);
        });
    }

    /** @return array{0: ?CommentRule, 1: ?string} the first rule that fits, else a note on why none did */
    private function match(ChannelConnection $c, array $comment): array
    {
        $rules = CommentRule::where('is_active', true)->get()->filter(fn (CommentRule $r) => $r->covers($c) && $this->onPost($r, $comment['post_id']));
        // Rules for chosen posts first, then words, then the AI, then "any comment"; the oldest first within each.
        $rank = fn (CommentRule $r) => [$r->post_scope === 'selected' ? 0 : 1, ['keywords' => 0, 'ai_intent' => 1, 'any' => 2][$r->trigger_type] ?? 3, $r->created_at?->getTimestamp() ?? 0];
        $note = null;
        foreach ($rules->sortBy([fn ($a, $b) => $rank($a) <=> $rank($b)]) as $rule) {
            if ($rule->trigger_type === 'any' || ($rule->trigger_type === 'keywords' && self::keywordsMatch($rule->keywords ?? [], (string) $rule->match_type, $comment['text']))) {
                return [$rule, null];
            }
            if ($rule->trigger_type === 'ai_intent') {
                [$yes, $problem] = $this->intentMatches($rule, $comment['text']);
                if ($yes) {
                    return [$rule, null];
                }
                $note ??= $problem;
            }
        }

        return [null, $note];
    }

    private function onPost(CommentRule $r, ?string $postId): bool
    {
        return $r->post_scope !== 'selected' || ($postId !== null && in_array($postId, array_column($r->posts ?? [], 'id'), true));
    }

    /** contains: any of the words appears in the comment. exact: the whole comment is one of them. Case and extra spaces don't count. */
    public static function keywordsMatch(array $keywords, string $type, string $text): bool
    {
        $norm = fn (string $s) => trim(preg_replace('/\s+/u', ' ', mb_strtolower($s)));
        $body = $norm($text);
        if ($body === '') {
            return false;
        }
        foreach ($keywords as $k) {
            $k = $norm((string) $k);
            if ($k === '') {
                continue;
            }
            if ($type === 'exact' ? trim($body, " \t.!?,") === $k : str_contains($body, $k)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Asks the AI whether the comment is what the rule looks for. Each check is one of the plan's AI replies when it
     * runs on the platform's AI; once they are used up the AI is not asked: the rule's keywords decide if it has any,
     * else it doesn't match (and the note says why).
     *
     * @return array{0: bool, 1: ?string}
     */
    private function intentMatches(CommentRule $rule, string $text): array
    {
        $intent = (string) $rule->intent;
        $text = trim($text);
        if ($text === '' || trim($intent) === '') {
            return [false, null];
        }
        try {
            $ai = app(ClaudeClient::class)->for('comment_dm');
            if (! $ai->isConfigured()) {
                return [false, 'AI is not set up, so the AI rule could not check this comment.'];
            }
            $businessId = (string) Tenant::id();
            if (! app(AiProviderResolver::class)->ownTarget($businessId, 'comment_dm') && ! app(EntitlementService::class)->checkLimit($businessId, 'ai_replies_per_month')['allowed']) {
                $keywords = $rule->keywords ?? [];
                if ($keywords && self::keywordsMatch($keywords, (string) $rule->match_type, $text)) {
                    return [true, null];
                }

                return [false, 'The plan\'s AI replies for this month are used up, so the AI rule was not checked'.($keywords ? ' (its keywords did not match).' : '.')];
            }
            $answer = $ai->complete(
                'You decide whether a social media comment matches what a business is looking for. Answer with YES or NO only.',
                [['role' => 'user', 'content' => "What the business is looking for:\n".mb_substr($intent, 0, 500)."\n\nThe comment:\n".mb_substr($text, 0, 1000)]],
                5, 0.0,
            );

            return [str_starts_with(strtoupper(trim($answer)), 'YES'), null];
        } catch (\Throwable $e) {
            Log::warning('[comment-dm] AI intent check failed', ['error' => $e->getMessage()]);

            // The workspace's own key failed or hit its spending limit: say why.
            return [false, $e instanceof AiProviderKeyException ? mb_substr($e->getMessage(), 0, 255) : 'The AI could not check this comment.'];
        }
    }

    /** Why this person is not answered again, or null. */
    private function repeat(CommentRule $rule, array $comment): ?string
    {
        $answered = CommentEvent::where('comment_rule_id', $rule->id)->where('author_id', $comment['from'])->whereIn('status', [CommentEvent::DONE, CommentEvent::PARTIAL]);
        if ($rule->once_per_post && $comment['post_id'] && (clone $answered)->where('post_id', $comment['post_id'])->exists()) {
            return 'Already answered this person on this post.';
        }
        if ($rule->cooldown_minutes > 0 && (clone $answered)->where('created_at', '>=', now()->subMinutes($rule->cooldown_minutes))->exists()) {
            return 'Answered this person a short while ago.';
        }

        return null;
    }

    private function act(ChannelConnection $c, CommentRule $rule, CommentEvent $event, array $comment): void
    {
        $actions = [];
        $count = ['hits' => 1];
        $name = trim((string) $comment['name']);
        $fill = fn (string $t) => trim(str_replace(['{name}', '{username}'], [$name, $name], $t));
        $facebook = CommentGraph::platform($c) === 'facebook';

        if ($rule->like_comment && $facebook) {
            $actions['like'] = $this->attempt($c, fn () => $this->graph->like($c, $comment['id']));
        }
        $replies = array_values(array_filter($rule->public_replies ?? [], fn ($t) => trim((string) $t) !== ''));
        if ($rule->public_reply && $replies) {
            // Turns through the texts so Meta doesn't see the same answer again and again.
            $index = (int) CommentRule::whereKey($rule->id)->value('reply_index');
            CommentRule::whereKey($rule->id)->increment('reply_index');
            $text = $fill($replies[$index % count($replies)]);
            $actions['public_reply'] = ['text' => $text] + $this->attempt($c, function () use ($c, $comment, $text) {
                if ($id = $this->graph->replyPublicly($c, $comment['id'], $text)) {
                    Cache::put(self::ownKey($id), true, now()->addDays(7));
                }
            });
            $count[$actions['public_reply']['status'] === 'sent' ? 'replies_sent' : 'replies_failed'] = 1;
        }
        if ($rule->send_dm && trim((string) $rule->dm_text) !== '') {
            $text = $fill((string) $rule->dm_text);
            $sent = null;
            $actions['dm'] = ['text' => $text] + $this->attempt($c, function () use ($c, $comment, $text, &$sent) {
                $sent = $this->graph->replyPrivately($c, $comment['id'], $text);
            });
            $count[$actions['dm']['status'] === 'sent' ? 'dms_sent' : 'dms_failed'] = 1;
            if ($sent) {
                $event->conversation_id = rescue(fn () => $this->toInbox($c, $comment, $rule, $text, $sent)?->id, null);
                if ($event->conversation_id && $rule->follow_up !== 'none') {
                    $event->follow_up_status = 'pending'; // starts when the person writes back (Meta allows one message until then)
                }
            }
        }

        $failed = collect($actions)->where('status', 'failed')->count();
        $event->fill(['actions' => $actions ?: null, 'status' => match (true) {
            ! $actions || $failed === 0 => CommentEvent::DONE,
            $failed === count($actions) => CommentEvent::FAILED,
            default => CommentEvent::PARTIAL,
        }])->save();
        DB::table('comment_rules')->where('id', $rule->id)->update(
            collect($count)->mapWithKeys(fn ($n, $col) => [$col => DB::raw($col.' + '.$n)])->all() + ['last_triggered_at' => now(), 'updated_at' => now()]
        );
    }

    /** @return array{status: string, error?: string} */
    private function attempt(ChannelConnection $c, callable $call): array
    {
        try {
            $call();
            if (! empty($c->details['comments_error'])) {
                $c->forceFill(['details' => array_merge($c->details, ['comments_error' => null])])->save();
            }

            return ['status' => 'sent'];
        } catch (WhatsAppException $e) {
            if (in_array($e->metaCode, CommentGraph::PERMISSION_CODES, true)) {
                $c->forceFill(['details' => array_merge($c->details ?? [], ['comments_error' => mb_substr($e->getMessage(), 0, 500)])])->save();
            }

            return ['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 500)];
        } catch (\Throwable $e) {
            Log::warning('[comment-dm] action failed', ['connection_id' => $c->id, 'error' => $e->getMessage()]);

            return ['status' => 'failed', 'error' => 'Something went wrong.'];
        }
    }

    /** The private reply as a sent message in the person's Messenger or Instagram chat. */
    private function toInbox(ChannelConnection $c, array $comment, CommentRule $rule, string $text, array $sent): ?Conversation
    {
        // Meta answers with the id the person has in the chat; Instagram's comment author id is the same one.
        $to = $sent['recipient_id'] ?? (CommentGraph::platform($c) === 'instagram' ? $comment['from'] : null);
        if (! $to) {
            return null;
        }
        $identity = ChannelIdentity::with('contact')->where('channel_connection_id', $c->id)->where('external_id', $to)->first();
        $contact = $identity?->contact;
        if (! $contact) {
            $label = Conversation::CHANNELS[$c->type];
            $contact = Contact::create(['name' => mb_substr(trim((string) $comment['name']) ?: $label.' customer '.strtoupper(substr($to, -4)), 0, 255),
                'source' => $this->contacts->ensureSource($label), 'allow_campaign' => false]);
            ContactCreated::dispatch($contact);
            if ($identity) {
                $identity->update(['contact_id' => $contact->id]);
            } else {
                ChannelIdentity::create(['channel_connection_id' => $c->id, 'external_id' => $to, 'contact_id' => $contact->id,
                    'username' => $c->type === Conversation::INSTAGRAM && $comment['name'] ? mb_substr($comment['name'], 0, 100) : null, 'last_seen_at' => now()]);
            }
        }
        $conversation = $this->conversations->findOrCreateOnChannel($contact, $c->type);
        $message = Message::create([
            'conversation_id' => $conversation->id, 'direction' => 'outbound', 'type' => 'text', 'text' => $text,
            'payload' => ['comment_dm' => ['rule_id' => $rule->id, 'comment_id' => $comment['id'], 'post_id' => $comment['post_id'], 'comment' => mb_substr($comment['text'], 0, 500)]],
            'sender_type' => 'bot', 'status' => 'sent', 'sent_at' => now(),
            'wamid' => $sent['message_id'] ? Channels::messageKey($c->id, $to, $sent['message_id']) : null,
        ]);
        $conversation->forceFill(['last_message_at' => $message->created_at ?? now(), 'last_message_preview' => MessageFormatter::preview('text', $text)])->save();
        $contact->forceFill(['last_message_at' => now()])->saveQuietly();
        Realtime::emit(new MessageCreated($c->business_id, ['conversation_id' => $conversation->id, 'message' => $this->formatter->formatOne($message)]));
        $this->conversations->broadcast($conversation);

        return $conversation;
    }

    private static function ownKey(string $commentId): string
    {
        return 'comment-dm:own:'.$commentId;
    }

    /** @return Collection<int, CommentEvent> */
    public static function pendingFollowUps(string $conversationId): Collection
    {
        return CommentEvent::with('rule')->where('conversation_id', $conversationId)->where('follow_up_status', 'pending')
            ->where('created_at', '>=', now()->subDays(7))->latest()->get();
    }
}
