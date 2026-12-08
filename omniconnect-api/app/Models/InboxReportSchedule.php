<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/** Weekly analytics e-mail report schedule (report_day @ 09:00 in `timezone`). */
class InboxReportSchedule extends TenantModel
{
    use SoftDeletes;

    protected $table = 'inbox_report_schedules';

    protected $hidden = ['arm_token', 'run_token', 'processing_week_key', 'processing_started_at', 'deleted_at'];

    protected function casts(): array
    {
        return [
            'recipients' => 'array',
            'is_active' => 'boolean',
            'last_sent_at' => 'datetime',
            'next_run_at' => 'datetime',
            'processing_started_at' => 'datetime',
        ];
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
