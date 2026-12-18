<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A saved reply. With auto_reply on, a customer message matching its keywords is answered with it.
 * It may carry one file (media_id: image, video or document) that is sent with the text.
 */
class CannedResponse extends TenantModel
{
    /** Placeholders a saved reply may use; the platform composer fills the same ones. */
    public const VARIABLES = ['name', 'first_name', 'phone', 'email', 'business_name'];

    /** Kinds of file a reply may carry (MediaUpload::media_type). */
    public const MEDIA_TYPES = ['image', 'video', 'document'];

    /** Longest text WhatsApp shows as a file's caption; longer text goes in its own message after the file. */
    public const CAPTION_LIMIT = 1024;

    public function media(): BelongsTo
    {
        return $this->belongsTo(MediaUpload::class, 'media_id');
    }

    protected $attributes = ['match_type' => 'contains', 'auto_reply' => false, 'is_active' => true, 'usage_count' => 0];

    protected function casts(): array
    {
        return [
            'trigger_keywords' => 'array', 'channels' => 'array', 'auto_reply' => 'boolean', 'is_active' => 'boolean',
            'usage_count' => 'integer', 'last_used_at' => 'datetime',
        ];
    }

    /** Used on this channel (Conversation::CHANNELS key)? No channels set = every channel. */
    public function appliesTo(?string $channel): bool
    {
        return ! $this->channels || in_array($channel ?: Conversation::WHATSAPP, $this->channels, true);
    }

    /** Replies used on this channel: those for every channel and those listing it. */
    public function scopeForChannel(Builder $query, string $channel): Builder
    {
        return $query->where(fn ($q) => $q->whereNull('channels')->orWhereJsonContains('channels', $channel));
    }

    /** Fills {{name}}, {{first_name}}, {{phone}}, {{email}} and {{business_name}}; other {{…}} stay as written. */
    public static function render(string $body, ?Contact $contact, ?string $businessName): string
    {
        if (! str_contains($body, '{{')) {
            return $body;
        }
        $name = trim((string) $contact?->name);
        $values = [
            'name' => $name,
            'first_name' => $name === '' ? '' : explode(' ', $name)[0],
            'phone' => (string) $contact?->plusNumber(),
            'email' => (string) $contact?->email,
            'business_name' => (string) $businessName,
        ];

        return (string) preg_replace_callback('/\{\{\s*([a-z_]+)\s*\}\}/i', fn ($m) => $values[strtolower($m[1])] ?? $m[0], $body);
    }
}
