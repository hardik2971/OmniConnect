<?php

namespace App\Jobs\Landing;

use App\Services\Landing\LandingNotificationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;

/** Team broadcast to every subscribed website browser (large audiences run here). */
class BroadcastLandingNotification implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 1800;

    public int $tries = 1;

    public function __construct(public array $params) {}

    public function handle(LandingNotificationService $service): void
    {
        $c = $service->broadcast($this->params);
        Log::info("[landing-push] broadcast finished: {$c['sent']} sent, {$c['deactivated']} deactivated, {$c['failed']} failed of {$c['total']}");
    }
}
