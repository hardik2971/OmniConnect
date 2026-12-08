<?php

namespace App\Jobs\Landing;

use App\Models\LandingPageNotification;
use App\Services\Landing\LandingNotificationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Welcome push right after a visitor turns notifications on. */
class SendLandingWelcomePush implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 2;

    public function __construct(public string $rowId) {}

    public function handle(LandingNotificationService $service): void
    {
        $row = LandingPageNotification::query()->find($this->rowId);
        if ($row) {
            $service->sendWelcome($row);
        }
    }
}
