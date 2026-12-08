<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/** A broadcast (single_send) or drip campaign. */
class Campaign extends TenantModel
{
    use SoftDeletes;

    public const STATUS_DRAFT = 'draft';
    public const STATUS_SCHEDULED = 'scheduled';
    public const STATUS_SENDING = 'sending';
    public const STATUS_SENT = 'sent';
    public const STATUS_PAUSED = 'paused';
    public const STATUS_CANCELLED = 'cancelled';
    public const STATUS_FAILED = 'failed';

    public const STATUSES = ['draft', 'scheduled', 'sending', 'sent', 'paused', 'cancelled', 'failed'];
    public const TERMINAL_STATUSES = ['sent', 'failed', 'cancelled'];

    public const TYPE_SINGLE_SEND = 'single_send';
    public const TYPE_DRIP = 'drip';

    public const AUDIENCE_TYPES = ['segment', 'contact_list', 'all_contacts', 'tags'];
    public const REACH_TEMPLATE = 'template';
    public const REACH_SESSION_MESSAGE = 'session_message';

    protected function casts(): array
    {
        return [
            'tag_ids' => 'array',
            'template_variables' => 'array',
            'scheduled_at' => 'datetime',
            'published_at' => 'datetime',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'auto_retry_until' => 'datetime',
            'auto_retry_enabled' => 'boolean',
            'sms_fallback_enabled' => 'boolean',
            'total_recipients' => 'integer',
            'sent_count' => 'integer',
            'delivered_count' => 'integer',
            'read_count' => 'integer',
            'failed_count' => 'integer',
            'skipped_count' => 'integer',
        ];
    }

    public function isDrip(): bool
    {
        return $this->campaign_type === self::TYPE_DRIP;
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function messageTemplate(): BelongsTo
    {
        return $this->belongsTo(MessageTemplate::class, 'message_template_id');
    }

    public function drip(): BelongsTo
    {
        return $this->belongsTo(Drip::class)->withTrashed();
    }

    public function segment(): BelongsTo
    {
        return $this->belongsTo(Segment::class);
    }

    public function recipients(): HasMany
    {
        return $this->hasMany(CampaignContact::class);
    }

    public function dripRecipients(): HasMany
    {
        return $this->hasMany(DripRecipient::class);
    }
}
