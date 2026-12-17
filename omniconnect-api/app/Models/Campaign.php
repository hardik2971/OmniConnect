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
            'fallback_channels' => 'array',
            'fallback_after_minutes' => 'integer',
            'total_recipients' => 'integer',
            'sent_count' => 'integer',
            'delivered_count' => 'integer',
            'read_count' => 'integer',
            'failed_count' => 'integer',
            'skipped_count' => 'integer',
        ];
    }

    /** The WhatsApp number of the workspace, as a campaign channel; any other channel is a channel connection id. */
    public const CHANNEL_WHATSAPP = 'whatsapp';

    /** Sends on a channel other than WhatsApp, or falls back to other channels. Older campaigns are neither. */
    public function isMultiChannel(): bool
    {
        return (bool) $this->channel_connection_id || ! empty($this->fallback_channels);
    }

    /** The channel tried first: "whatsapp" or a channel connection id. */
    public function primaryChannel(): string
    {
        return $this->channel_connection_id ?: self::CHANNEL_WHATSAPP;
    }

    /** @return string[] the channels in the order they are tried */
    public function cascade(): array
    {
        return array_values(array_unique(array_merge([$this->primaryChannel()], array_values((array) ($this->fallback_channels ?? [])))));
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
