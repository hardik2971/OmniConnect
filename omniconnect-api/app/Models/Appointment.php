<?php

namespace App\Models;

use App\Jobs\Connectors\PushAppointmentToCalendar;
use App\Services\Connectors\OAuthAccountService;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Appointment extends TenantModel
{
    public const STATUSES = ['scheduled', 'completed', 'cancelled', 'no_show'];

    protected static function booted(): void
    {
        static::saved(function (self $a) {
            if (ConnectedAccount::withoutGlobalScopes()->where('business_id', $a->business_id)->where('provider', OAuthAccountService::GOOGLE_CALENDAR)->exists()) {
                PushAppointmentToCalendar::dispatch($a->business_id, $a->id)->afterCommit();
            }
        });
    }

    protected function casts(): array
    {
        return ['starts_at' => 'datetime', 'ends_at' => 'datetime', 'busy_until' => 'datetime'];
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    public function staff(): BelongsTo
    {
        return $this->belongsTo(StaffMember::class, 'staff_member_id');
    }

    public function link(): BelongsTo
    {
        return $this->belongsTo(SchedulingLink::class, 'scheduling_link_id');
    }
}
