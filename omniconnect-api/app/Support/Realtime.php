<?php

namespace App\Support;

use Illuminate\Support\Facades\Log;

/**
 * Fire-and-forget broadcasting: a websocket outage (or Reverb not running in dev) must never
 * fail the HTTP request or the webhook job that produced the event.
 */
class Realtime
{
    public static function emit(object $event): void
    {
        try {
            broadcast($event);
        } catch (\Throwable $e) {
            Log::warning('Realtime broadcast failed', ['event' => $event::class, 'error' => $e->getMessage()]);
        }
    }
}
