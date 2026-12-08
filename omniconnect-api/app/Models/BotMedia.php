<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

/** A file uploaded for a bot flow, stored on the `public` disk under bot-media/. */
class BotMedia extends TenantModel
{
    public const DIR = 'bot-media';

    protected $table = 'bot_media';

    protected $appends = ['url'];

    protected function casts(): array
    {
        return ['filesize' => 'integer'];
    }

    public function flow(): BelongsTo
    {
        return $this->belongsTo(BotFlow::class, 'flow_id');
    }

    public static function pathFor(string $sysFilename): string
    {
        return self::DIR.'/'.$sysFilename;
    }

    public static function publicUrl(string $sysFilename): string
    {
        return Storage::disk('public')->url(self::pathFor($sysFilename));
    }

    public function getUrlAttribute(): string
    {
        return self::publicUrl((string) $this->sys_filename);
    }
}
