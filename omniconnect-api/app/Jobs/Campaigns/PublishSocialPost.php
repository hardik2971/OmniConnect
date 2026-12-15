<?php

namespace App\Jobs\Campaigns;

use App\Models\SocialPost;
use App\Services\Social\SocialPublisher;
use App\Support\Tenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class PublishSocialPost implements ShouldQueue
{
    use Queueable;

    /** Never repeated by the queue: a second run could post twice. */
    public int $tries = 1;

    public int $timeout = 85;

    public function __construct(public string $businessId, public string $postId, public int $waits = 0) {}

    public function handle(SocialPublisher $publisher): void
    {
        Tenant::run($this->businessId, function () use ($publisher) {
            $post = SocialPost::with('media')->find($this->postId);
            if ($post?->status === 'publishing') {
                $publisher->run($post, $this->waits);
            }
        });
    }

    public function failed(?\Throwable $e): void
    {
        Tenant::run($this->businessId, function () {
            $post = SocialPost::find($this->postId);
            if ($post?->status === 'publishing') {
                $post->update(['status' => 'failed', 'targets' => array_map(fn ($t) => ($t['status'] ?? '') === 'published' ? $t
                    : ['status' => 'failed', 'error' => 'Publishing stopped before it finished. Check the Page before you try again.'] + $t, $post->targets)]);
            }
        });
    }
}
