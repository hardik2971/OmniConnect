<?php

namespace App\Services\Social;

use App\Exceptions\WhatsAppException;
use App\Jobs\Campaigns\PublishSocialPost;
use App\Models\SocialPost;
use App\Services\Connectors\ConnectorException;
use App\Services\Connectors\MetaPagesService;
use App\Services\WhatsApp\WhatsAppCloudService;
use Illuminate\Support\Facades\Log;

/** Publishes a post on each chosen Page and Instagram account. A place that worked is never posted to twice. */
class SocialPublisher
{
    /** Instagram prepares a video first; it is asked again this often. */
    private const WAIT_SECONDS = 20;

    private const MAX_WAITS = 30;

    public function __construct(private MetaPagesService $pages, private WhatsAppCloudService $graph) {}

    /** Why this post can't go out as it is, or null. */
    public static function problem(?string $text, ?string $mediaType, array $targets): ?string
    {
        $instagram = in_array('instagram', array_column($targets, 'type'), true);

        return match (true) {
            trim((string) $text) === '' && ! $mediaType => 'Write something or add a picture.',
            $instagram && ! $mediaType => 'Instagram needs a picture or a video.',
            $instagram && mb_strlen((string) $text) > 2200 => 'Instagram allows at most 2,200 characters.',
            $mediaType && ! in_array($mediaType, ['image', 'video'], true) => 'Use a picture or a video.',
            default => null,
        };
    }

    public function run(SocialPost $post, int $waits = 0): void
    {
        $targets = $post->targets;
        try {
            $pages = collect($this->pages->all())->keyBy('id');
        } catch (ConnectorException|WhatsAppException $e) {
            $this->finish($post, array_map(fn ($t) => ($t['status'] ?? '') === 'published' ? $t : ['status' => 'failed', 'error' => $e->getMessage()] + $t, $targets));

            return;
        }
        $waiting = false;
        foreach ($targets as $i => $t) {
            if (in_array($t['status'] ?? 'waiting', ['published', 'failed'], true)) {
                continue;
            }
            try {
                $page = $pages[$t['page_id']] ?? throw new ConnectorException('This Page is no longer among the Pages you allowed. Connect Facebook again.');
                $targets[$i] = $t['type'] === 'facebook' ? $this->facebook($post, $page, $t) : $this->instagram($post, $page, $t);
            } catch (\Throwable $e) {
                if (! $e instanceof ConnectorException && ! $e instanceof WhatsAppException) {
                    Log::error('[social] publishing failed', ['post_id' => $post->id, 'error' => $e->getMessage()]);
                }
                $targets[$i] = ['status' => 'failed', 'error' => $e instanceof ConnectorException || $e instanceof WhatsAppException ? mb_substr($e->getMessage(), 0, 500) : 'Something went wrong.'] + $t;
            }
            $waiting = $waiting || $targets[$i]['status'] === 'waiting';
            $post->update(['targets' => $targets]); // saved after each place, so a crash can't post twice
        }
        if (! $waiting) {
            $this->finish($post, $targets);
        } elseif ($waits >= self::MAX_WAITS) {
            $this->finish($post, array_map(fn ($t) => ($t['status'] ?? '') === 'waiting' ? ['status' => 'failed', 'error' => 'Instagram took too long to prepare the video. Try a shorter one.'] + $t : $t, $targets));
        } else {
            PublishSocialPost::dispatch($post->business_id, $post->id, $waits + 1)->delay(self::WAIT_SECONDS);
        }
    }

    private function facebook(SocialPost $post, array $page, array $t): array
    {
        $link = $this->link($post);
        [$path, $body] = match ($post->media?->media_type) {
            'image' => ['photos', ['url' => $link, 'caption' => $post->text]],
            'video' => ['videos', ['file_url' => $link, 'description' => $post->text]],
            default => ['feed', ['message' => $post->text]],
        };
        $res = $this->call($page, 'POST', $page['id'].'/'.$path, array_filter($body));

        return ['status' => 'published', 'post_id' => $res['post_id'] ?? $res['id'] ?? null, 'error' => null] + $t;
    }

    /** Two steps: Instagram fetches the file into a container, and the container is published when it is ready. */
    private function instagram(SocialPost $post, array $page, array $t): array
    {
        $account = $page['instagram']['id'] ?? throw new ConnectorException('No Instagram account is linked to this Page any more.');
        if (empty($t['container_id'])) {
            $file = $post->media?->media_type === 'video' ? ['media_type' => 'REELS', 'video_url' => $this->link($post)] : ['image_url' => $this->link($post)];
            $t['container_id'] = $this->call($page, 'POST', $account.'/media', $file + array_filter(['caption' => $post->text]))['id'];
        }
        $state = $this->call($page, 'GET', $t['container_id'], ['fields' => 'status_code,status'])['status_code'] ?? 'FINISHED';
        if ($state === 'IN_PROGRESS') {
            return ['status' => 'waiting'] + $t;
        }
        if ($state !== 'FINISHED' && $state !== 'PUBLISHED') {
            throw new ConnectorException('Instagram could not use this file. Pictures must be JPG; videos MP4, up to 15 minutes.');
        }
        $id = $state === 'PUBLISHED' ? null : $this->call($page, 'POST', $account.'/media_publish', ['creation_id' => $t['container_id']])['id'] ?? null;

        return ['status' => 'published', 'post_id' => $id, 'error' => null] + $t;
    }

    private function link(SocialPost $post): ?string
    {
        if (! $post->media) {
            return null;
        }
        $url = (string) $post->media->publicUrl();
        if (! str_starts_with($url, 'https://')) {
            throw new ConnectorException('Facebook fetches the file itself, so it needs a public https address.');
        }

        return $url;
    }

    private function finish(SocialPost $post, array $targets): void
    {
        $done = count(array_filter($targets, fn ($t) => $t['status'] === 'published'));
        $post->update(['targets' => $targets, 'status' => $done === count($targets) ? 'published' : ($done ? 'partly' : 'failed'), 'published_at' => $done ? now() : null]);
    }

    private function call(array $page, string $method, string $path, array $data): array
    {
        return $this->graph->graphWithToken($page['access_token'], $method, $path, $data, 'Facebook did not accept the post.');
    }
}
