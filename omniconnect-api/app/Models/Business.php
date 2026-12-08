<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class Business extends BaseModel
{
    use SoftDeletes;

    protected $guarded = ['id'];

    protected $hidden = ['access_token', 'two_factor_secret'];

    protected function casts(): array
    {
        return [
            'websites' => 'array',
            'is_active' => 'boolean',
            'is_coexistence' => 'boolean',
            'calling_enabled' => 'boolean',
            'two_factor_enabled' => 'boolean',
            'phone_masking_enabled' => 'boolean',
            'phone_masking_except_team_inbox' => 'boolean',
            'access_token' => 'encrypted',
            'two_factor_secret' => 'encrypted',
            'connected_at' => 'datetime',
            'disconnected_at' => 'datetime',
            'catalog_connected_at' => 'datetime',
            'profile_synced_at' => 'datetime',
            'logo_synced_at' => 'datetime',
            'trial_ends_at' => 'datetime',
            'tokens_invalidated_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Business $business) {
            if (empty($business->business_code)) {
                do {
                    $code = strtoupper(Str::random(8));
                } while (static::withTrashed()->where('business_code', $code)->exists());
                $business->business_code = $code;
            }
        });
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_user_id');
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class)
            ->using(BusinessUser::class)
            ->withPivot(['id', 'roles', 'is_active', 'accepted_at'])
            ->withTimestamps();
    }

    public function isChannelConnected(): bool
    {
        return $this->channel_status === 'connected' && $this->phone_number_id && $this->access_token;
    }
}
