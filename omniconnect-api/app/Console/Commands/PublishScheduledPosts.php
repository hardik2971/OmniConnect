<?php

namespace App\Console\Commands;

use App\Jobs\Campaigns\PublishSocialPost;
use App\Models\SocialPost;
use Illuminate\Console\Command;

class PublishScheduledPosts extends Command
{
    protected $signature = 'social:publish-scheduled';

    protected $description = 'Publish social posts whose time has come';

    public function handle(): int
    {
        SocialPost::withoutGlobalScopes()->where('status', 'scheduled')->where('scheduled_at', '<=', now())->limit(200)->get()->each(function (SocialPost $p) {
            // Only the run that changes the status sends it.
            if (SocialPost::withoutGlobalScopes()->whereKey($p->id)->where('status', 'scheduled')->update(['status' => 'publishing'])) {
                PublishSocialPost::dispatch($p->business_id, $p->id);
            }
        });

        return self::SUCCESS;
    }
}
