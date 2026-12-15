<?php

namespace App\Jobs\Connectors;

use App\Models\Appointment;
use App\Services\Connectors\GoogleCalendarService;
use App\Support\Tenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Mirrors one appointment, as it is now, in Google Calendar. */
class PushAppointmentToCalendar implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 60;

    public array $backoff = [30, 300];

    public function __construct(public string $businessId, public string $appointmentId) {}

    public function handle(GoogleCalendarService $calendar): void
    {
        Tenant::run($this->businessId, function () use ($calendar) {
            if ($appointment = Appointment::find($this->appointmentId)) {
                $calendar->push($appointment);
            }
        });
    }
}
