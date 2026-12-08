<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/** Account summary e-mail report (Settings → Send report schedule): day | week | month @ 09:00 business time. */
class AccountReportSchedule extends TenantModel
{
    use SoftDeletes;

    public const REPEATS = ['day', 'week', 'month'];

    protected $hidden = ['deleted_at'];

    protected function casts(): array
    {
        return [
            'recipients' => 'array',
            'is_active' => 'boolean',
            'last_sent_at' => 'datetime',
            'next_sent_at' => 'datetime',
        ];
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
