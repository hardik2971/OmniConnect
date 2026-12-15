<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/** A chat button a business puts on its website. */
class ChatWidget extends TenantModel
{
    public const DEFAULTS = [
        'avatar_url' => null,
        'shape' => 'circle',            // circle | rounded | square | pill
        'position' => 'right',          // right | left
        'button_text' => 'Chat with us', // pill only
        'icon_url' => null,
        'accent_color' => '#0E7C66',
        'title' => 'Hi there',
        'subtitle' => 'Ask us anything. We usually reply within a few minutes.',
        'ask_name' => 'off',            // off | optional | required
        'ask_email' => 'off',
        'ask_phone' => 'off',
        'allow_files' => true,
    ];

    protected function casts(): array
    {
        return ['settings' => 'array', 'allowed_domains' => 'array', 'is_active' => 'boolean'];
    }

    protected static function booted(): void
    {
        static::creating(function (self $w) {
            $w->public_key = $w->public_key ?: 'wgt_'.Str::lower(Str::random(24));
        });
    }

    public function visitors(): HasMany
    {
        return $this->hasMany(ChatWidgetVisitor::class);
    }

    /** Settings with every option filled in. */
    public function options(): array
    {
        return array_merge(self::DEFAULTS, array_intersect_key($this->settings ?? [], self::DEFAULTS));
    }

    /** Whether a page at this origin may use the widget. Subdomains of an allowed website count. */
    public function allowsOrigin(?string $origin): bool
    {
        $allowed = $this->allowed_domains ?: [];
        if (! $allowed) {
            return true;
        }
        $host = strtolower((string) parse_url((string) $origin, PHP_URL_HOST));

        return $host !== '' && collect($allowed)->contains(fn ($d) => $host === $d || str_ends_with($host, '.'.$d));
    }

    public function embedCode(): string
    {
        return '<script src="'.rtrim((string) config('app.url'), '/').'/widget/v1/loader.js" data-widget-key="'.$this->public_key.'" async></script>';
    }
}
