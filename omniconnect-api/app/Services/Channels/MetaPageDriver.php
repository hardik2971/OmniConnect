<?php

namespace App\Services\Channels;

use App\Exceptions\WhatsAppException;
use App\Models\ChannelConnection;
use App\Models\Conversation;
use App\Services\Social\Comments\CommentGraph;
use App\Services\WhatsApp\WhatsAppCloudService;
use App\Support\SafeUrlFetcher;

/** What Messenger and Instagram share: both send through a Facebook Page and its token. */
abstract class MetaPageDriver extends ChannelDriver
{
    private const FIELDS = 'messages,messaging_postbacks,message_deliveries,message_reads';

    public function __construct(protected WhatsAppCloudService $graph, private SafeUrlFetcher $files) {}

    /** Also asks for comments (Comment to DM) when the Page's permissions allow it; messages alone otherwise. */
    public function activate(ChannelConnection $c): void
    {
        app(CommentGraph::class)->subscribe($c, explode(',', self::FIELDS));
    }

    /** @return list<string> the fields the Page always needs, for linking it again */
    public static function messageFields(): array
    {
        return explode(',', self::FIELDS);
    }

    /** The Page stays linked while the other channel of the same Page is still in use. */
    public function deactivate(ChannelConnection $c): void
    {
        $shared = ChannelConnection::query()->whereKeyNot($c->id)->where('status', ChannelConnection::CONNECTED)
            ->whereIn('type', [Conversation::MESSENGER, Conversation::INSTAGRAM])->get()->contains(fn ($o) => $o->secret('page_id') === $c->secret('page_id'));
        if (! $shared) {
            $this->graph($c->secret('access_token'), 'DELETE', $c->secret('page_id').'/subscribed_apps');
        }
    }

    public function send(ChannelConnection $c, string $to, array $m): ?string
    {
        $text = empty($m['location']) ? (string) ($m['text'] ?? '') : self::place($m['location']);
        $id = null;
        if (! empty($m['media'])) {
            $link = self::publicLink($m['media']);
            $type = match ($m['media']['type']) {
                'image', 'sticker' => 'image', 'video' => 'video', 'audio' => 'audio', default => 'file',
            };
            if ($type === 'file' && ! $this->sendsFiles()) {
                $text = trim($text."\n".$link);
            } else {
                $id = $this->post($c, $to, ['attachment' => ['type' => $type, 'payload' => ['url' => $link]]]);
            }
        }
        $replies = array_map(fn ($o) => ['content_type' => 'text', 'title' => mb_substr($o['title'], 0, 20), 'payload' => $o['id']], array_slice($m['options'] ?? [], 0, 13));
        $parts = self::parts($text);
        foreach ($parts as $i => $part) {
            $id = $this->post($c, $to, ['text' => $part] + ($replies && $i === count($parts) - 1 ? ['quick_replies' => $replies] : []));
        }

        return $id;
    }

    protected function sendsFiles(): bool
    {
        return true;
    }

    private function post(ChannelConnection $c, string $to, array $message): ?string
    {
        $res = $this->graph($c->secret('access_token'), 'POST', $c->secret('page_id').'/messages', [
            'recipient' => ['id' => $to], 'messaging_type' => 'RESPONSE', 'message' => $message,
        ]);

        return $res['message_id'] ?? null;
    }

    /** @param  array  $payload  one entry of Meta's webhook */
    public function events(ChannelConnection $c, array $payload): array
    {
        $events = [];
        foreach ($payload['messaging'] ?? [] as $e) {
            $from = (string) ($e['sender']['id'] ?? '');
            // Echoes are the Page's own messages.
            if ($from === '' || $from === $c->external_id || ! empty($e['message']['is_echo'])) {
                continue;
            }
            $at = isset($e['timestamp']) ? intdiv((int) $e['timestamp'], 1000) : null;
            if (isset($e['read'])) {
                $events[] = ['kind' => 'read', 'from' => $from, 'at' => isset($e['read']['watermark']) ? intdiv((int) $e['read']['watermark'], 1000) : $at];
            } elseif (isset($e['delivery'])) {
                foreach ($e['delivery']['mids'] ?? [] as $mid) {
                    $events[] = ['kind' => 'status', 'from' => $from, 'id' => (string) $mid, 'status' => 'delivered'];
                }
            } elseif (isset($e['postback'])) {
                $events[] = ['kind' => 'message', 'from' => $from, 'at' => $at, 'id' => (string) ($e['postback']['mid'] ?? 'postback-'.($e['timestamp'] ?? '')),
                    'option' => (string) ($e['postback']['payload'] ?? ''), 'text' => $e['postback']['title'] ?? null];
            } elseif (isset($e['message']['mid']) && empty($e['message']['is_deleted'])) {
                array_push($events, ...$this->messageEvents($e['message'], ['kind' => 'message', 'from' => $from, 'at' => $at]));
            }
        }

        return $events;
    }

    private function messageEvents(array $m, array $base): array
    {
        $base += ['id' => (string) $m['mid'], 'text' => $m['text'] ?? null, 'option' => $m['quick_reply']['payload'] ?? null, 'reply_to' => $m['reply_to']['mid'] ?? null];
        $events = [];
        foreach (array_slice($m['attachments'] ?? [], 0, 10) as $i => $a) {
            $url = (string) ($a['payload']['url'] ?? '');
            $type = ['image' => 'image', 'video' => 'video', 'audio' => 'audio', 'file' => 'document'][$a['type'] ?? ''] ?? null;
            $row = ['id' => $base['id'].($i ? '-'.$i : ''), 'text' => $i ? null : $base['text']];
            // A shared post or story mention has no file: its link is shown instead.
            $events[] = ($type && $url !== ''
                ? $row + ['media' => ['type' => $type, 'url' => $url]]
                : ['text' => trim($row['text'].' '.($url !== '' ? $url : '['.str_replace('_', ' ', $a['type'] ?? 'attachment').']'))] + $row) + $base;
        }

        return $events ?: [$base];
    }

    public function download(ChannelConnection $c, array $media): ?array
    {
        $res = $this->files->get($media['url'], 25_000_000);

        return $res->successful() ? [$res->body(), $res->header('Content-Type') ?: null] : null;
    }

    protected function graph(string $token, string $method, string $path, array $data = []): array
    {
        return $this->graph->graphWithToken($token, $method, $path, $data, 'Facebook did not accept the request.');
    }

    protected function page(array $input): array
    {
        $id = trim((string) ($input['page_id'] ?? ''));
        $token = trim((string) ($input['access_token'] ?? ''));
        if (! ctype_digit($id) || $token === '') {
            throw new WhatsAppException('Choose a Facebook Page.', null, 422);
        }
        // Only the Page's own token reads "me" as that Page, so nobody can link a Page they don't manage.
        $page = $this->graph($token, 'GET', 'me', ['fields' => 'id,name,instagram_business_account{id,username,name}']);
        if (($page['id'] ?? null) !== $id) {
            throw new WhatsAppException('This token doesn\'t belong to this Page.', null, 422);
        }

        return $page + ['token' => $token];
    }
}
