<?php

namespace App\Console\Commands\Landing;

use App\Services\Landing\LandingNotificationService;
use Illuminate\Console\Command;

/** Retention for landing_page_notifications (port of landing-retention-scheduler, every 12h). */
class PruneLandingDevices extends Command
{
    protected $signature = 'landing:prune-devices';

    protected $description = 'Delete website devices that cannot receive push and have not visited for 13 months';

    public function handle(LandingNotificationService $service): int
    {
        $deleted = $service->pruneStale();
        $this->info("Deleted {$deleted} stale device row(s).");

        return self::SUCCESS;
    }
}
