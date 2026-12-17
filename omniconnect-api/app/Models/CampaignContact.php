<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One broadcast recipient row (reference: campaign_contacts). */
class CampaignContact extends TenantModel
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_QUEUED = 'queued';

    public const STATUS_SENT = 'sent';

    public const STATUS_DELIVERED = 'delivered';

    public const STATUS_READ = 'read';

    public const STATUS_FAILED = 'failed';

    public const STATUS_SKIPPED = 'skipped';

    /** Statuses meaning the message reached WhatsApp. */
    public const SENT_STATUSES = ['sent', 'delivered', 'read'];

    /** Statuses meaning it did not (yet) reach the customer. */
    public const NOT_SENT_STATUSES = ['failed', 'skipped', 'pending', 'queued'];

    public const AWAITING_STATUSES = ['pending', 'queued'];

    protected function casts(): array
    {
        return [
            'sent_at' => 'datetime',
            'delivered_at' => 'datetime',
            'read_at' => 'datetime',
            'failed_at' => 'datetime',
            'fallback_due_at' => 'datetime',
            // [{channel, channel_type, outcome: sent|failed|skipped|not_delivered, reason, error_code, error_message, at}]
            'attempts' => 'array',
        ];
    }

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(Campaign::class)->withTrashed();
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(Message::class);
    }
}
