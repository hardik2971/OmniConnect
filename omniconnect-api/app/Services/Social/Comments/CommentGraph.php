<?php

namespace App\Services\Social\Comments;

use App\Exceptions\WhatsAppException;
use App\Models\ChannelConnection;
use App\Models\Conversation;
use App\Services\Connectors\MetaPagesService;
use App\Services\Connectors\OAuthAccountService;
use App\Services\WhatsApp\WhatsAppCloudService;
use Illuminate\Support\Facades\Cache;

/**
 * The Graph API calls of Comment to DM, made with the Page token saved on the Messenger or Instagram channel.
 * Facebook: reply POST /{comment-id}/comments, like POST /{comment-id}/likes. Instagram: reply POST /{comment-id}/replies.
 * Both: private reply POST /{page-id}/messages with recipient.comment_id (one message per comment, within 7 days).
 */
class CommentGraph
{
    /** Page fields the app listens to. "feed" brings Facebook comments; Instagram comments come with the Page linked. */
    public const PAGE_FIELDS = 'messages,messaging_postbacks,message_deliveries,message_reads,feed';

    /** What each platform needs for Comment to DM. */
    public const PERMISSIONS = [
        'facebook' => ['pages_messaging', 'pages_manage_metadata', 'pages_read_engagement', 'pages_read_user_content', 'pages_manage_engagement'],
        'instagram' => ['pages_manage_metadata', 'pages_read_engagement', 'instagram_basic', 'instagram_manage_messages', 'instagram_manage_comments'],
    ];

    /** Meta error codes that mean a permission or the sign-in is missing. */
    public const PERMISSION_CODES = [3, 10, 190, 200, 230];

    public function __construct(private WhatsAppCloudService $graph, private OAuthAccountService $accounts, private MetaPagesService $pages) {}

    public static function platform(ChannelConnection $c): string
    {
        return $c->type === Conversation::INSTAGRAM ? 'instagram' : 'facebook';
    }

    public function replyPublicly(ChannelConnection $c, string $commentId, string $text): ?string
    {
        $edge = self::platform($c) === 'instagram' ? 'replies' : 'comments';
        $res = $this->call($c, 'POST', rawurlencode($commentId).'/'.$edge, ['message' => $text]);

        return isset($res['id']) ? (string) $res['id'] : null;
    }

    /** @return array{recipient_id: ?string, message_id: ?string} */
    public function replyPrivately(ChannelConnection $c, string $commentId, string $text): array
    {
        $res = $this->call($c, 'POST', $c->secret('page_id').'/messages', ['recipient' => ['comment_id' => $commentId], 'message' => ['text' => $text]]);

        return ['recipient_id' => isset($res['recipient_id']) ? (string) $res['recipient_id'] : null, 'message_id' => isset($res['message_id']) ? (string) $res['message_id'] : null];
    }

    /** Facebook only: Instagram's API can't like a comment. */
    public function like(ChannelConnection $c, string $commentId): void
    {
        $this->call($c, 'POST', rawurlencode($commentId).'/likes');
    }

    /** The latest posts of a Page, or media of an Instagram account, for choosing which ones a rule watches. */
    public function recentPosts(ChannelConnection $c, int $limit = 25): array
    {
        if (self::platform($c) === 'instagram') {
            $res = $this->call($c, 'GET', $c->external_id.'/media', ['fields' => 'id,caption,media_type,media_url,thumbnail_url,permalink,timestamp', 'limit' => $limit]);

            return array_map(fn ($m) => ['id' => (string) $m['id'], 'caption' => isset($m['caption']) ? mb_substr($m['caption'], 0, 300) : null,
                'thumbnail_url' => $m['thumbnail_url'] ?? (($m['media_type'] ?? '') === 'VIDEO' ? null : $m['media_url'] ?? null),
                'permalink' => $m['permalink'] ?? null, 'created_at' => $m['timestamp'] ?? null], $res['data'] ?? []);
        }
        $res = $this->call($c, 'GET', $c->secret('page_id').'/posts', ['fields' => 'id,message,full_picture,permalink_url,created_time', 'limit' => $limit]);

        return array_map(fn ($p) => ['id' => (string) $p['id'], 'caption' => isset($p['message']) ? mb_substr($p['message'], 0, 300) : null,
            'thumbnail_url' => $p['full_picture'] ?? null, 'permalink' => $p['permalink_url'] ?? null, 'created_at' => $p['created_time'] ?? null], $res['data'] ?? []);
    }

    /**
     * One post typed in by hand (an older post, a reel, or the post behind a boosted ad), read from Graph and checked to
     * belong to this Page or Instagram account. A Facebook id without the "{page-id}_" prefix gets it. Null when Meta
     * doesn't know the id or it belongs to someone else.
     *
     * @return ?array{id: string, caption: ?string, thumbnail_url: ?string, permalink: ?string, created_at: ?string}
     */
    public function findPost(ChannelConnection $c, string $id): ?array
    {
        $id = trim($id);
        try {
            if (self::platform($c) === 'instagram') {
                $m = $this->call($c, 'GET', rawurlencode($id), ['fields' => 'id,caption,media_type,media_url,thumbnail_url,permalink,timestamp,owner']);
                if ((string) ($m['owner']['id'] ?? '') !== (string) $c->external_id || empty($m['id'])) {
                    return null;
                }

                return ['id' => (string) $m['id'], 'caption' => isset($m['caption']) ? mb_substr($m['caption'], 0, 300) : null,
                    'thumbnail_url' => $m['thumbnail_url'] ?? (($m['media_type'] ?? '') === 'VIDEO' ? null : $m['media_url'] ?? null),
                    'permalink' => $m['permalink'] ?? null, 'created_at' => $m['timestamp'] ?? null];
            }
            $pageId = (string) $c->secret('page_id');
            $full = str_contains($id, '_') ? $id : $pageId.'_'.$id;
            if (! str_starts_with($full, $pageId.'_')) {
                return null; // a post id starts with the id of the Page that owns it
            }
            $p = $this->call($c, 'GET', rawurlencode($full), ['fields' => 'id,message,full_picture,permalink_url,created_time,from']);
            if (empty($p['id']) || (isset($p['from']['id']) && (string) $p['from']['id'] !== $pageId)) {
                return null;
            }

            return ['id' => (string) $p['id'], 'caption' => isset($p['message']) ? mb_substr($p['message'], 0, 300) : null,
                'thumbnail_url' => $p['full_picture'] ?? null, 'permalink' => $p['permalink_url'] ?? null, 'created_at' => $p['created_time'] ?? null];
        } catch (WhatsAppException $e) {
            // 100 / 803: no such object, or not visible to this Page's token.
            if (in_array($e->metaCode, [100, 803], true) || ($e->status >= 400 && $e->status < 500 && ! in_array($e->metaCode, self::PERMISSION_CODES, true))) {
                return null;
            }
            throw $e;
        }
    }

    /**
     * Links the Page to the app with the comment field too. When Meta refuses (a permission missing), the Page keeps
     * its messages and the channel is marked as not receiving comments, so connecting a channel never fails because of comments.
     */
    public function subscribe(ChannelConnection $c, array $baseFields): bool
    {
        $page = $c->secret('page_id');
        try {
            $this->graph->graphWithToken($c->secret('access_token'), 'POST', $page.'/subscribed_apps', ['subscribed_fields' => self::PAGE_FIELDS], 'Facebook did not accept the request.');
            $ok = true;
        } catch (WhatsAppException) {
            $this->graph->graphWithToken($c->secret('access_token'), 'POST', $page.'/subscribed_apps', ['subscribed_fields' => implode(',', $baseFields)], 'Facebook did not accept the request.');
            $ok = false;
        }
        $c->details = array_merge($c->details ?? [], ['comments_subscribed' => $ok]);

        return $ok;
    }

    /** Takes a fresh Page token from the Facebook sign-in (it may now carry more permissions) and links the Page again. */
    public function resubscribe(ChannelConnection $c, array $baseFields): bool
    {
        $fresh = rescue(fn () => $this->pages->find($c->secret('page_id'))['access_token'] ?? null, null, report: false);
        if ($fresh) {
            $c->credentials = array_merge($c->credentials ?? [], ['access_token' => $fresh]);
        }
        $ok = $this->subscribe($c, $baseFields);
        $c->details = array_merge($c->details ?? [], ['comments_error' => null]);
        $c->save();
        Cache::forget($this->permissionsKey());

        return $ok;
    }

    /**
     * Permissions granted to the Facebook sign-in, or null when nobody signed in to Facebook here (then they can't be read).
     *
     * @return ?list<string>
     */
    public function grantedPermissions(): ?array
    {
        $account = $this->accounts->account(OAuthAccountService::META);
        if (! $account) {
            return null;
        }

        return Cache::remember($this->permissionsKey(), 300, function () use ($account) {
            try {
                $res = $this->graph->graphWithToken($this->accounts->token($account), 'GET', 'me/permissions', [], 'Facebook did not give the permissions.');
            } catch (\Throwable) {
                return null;
            }

            return collect($res['data'] ?? [])->where('status', 'granted')->pluck('permission')->values()->all();
        });
    }

    private function permissionsKey(): string
    {
        return 'comment-dm:permissions:'.($this->accounts->account(OAuthAccountService::META)?->id ?? 'none');
    }

    private function call(ChannelConnection $c, string $method, string $path, array $data = []): array
    {
        return $this->graph->graphWithToken($c->secret('access_token'), $method, $path, $data, 'Facebook did not accept the request.');
    }
}
