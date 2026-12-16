<?php

namespace App\Models;

use App\Enums\Role;
use App\Support\Tenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, HasUuids, Notifiable;

    /** Interface languages the front has texts for. */
    public const LANGUAGES = ['en', 'hi', 'es'];

    protected $guarded = ['id'];

    protected $hidden = ['password', 'remember_token'];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'last_login_at' => 'datetime',
            'tokens_invalidated_at' => 'datetime',
            'is_active' => 'boolean',
            'is_email_verified' => 'boolean',
            'password' => 'hashed',
        ];
    }

    public function businesses(): BelongsToMany
    {
        return $this->belongsToMany(Business::class)
            ->using(BusinessUser::class)
            ->withPivot(['id', 'roles', 'is_active', 'accepted_at'])
            ->withTimestamps();
    }

    public function teams(): BelongsToMany
    {
        return $this->belongsToMany(Team::class)->using(TeamUser::class)->withPivot('id')->withTimestamps();
    }

    /** One of the OmniConnect team members who answer tickets of every workspace. The address must be verified. */
    public function isSupportAgent(): bool
    {
        return $this->is_active !== false && $this->is_email_verified && in_array(strtolower((string) $this->email), config('services.support.agents', []), true);
    }

    public function membership(?string $businessId = null): ?BusinessUser
    {
        $businessId ??= Tenant::id();

        return $businessId
            ? BusinessUser::where('business_id', $businessId)->where('user_id', $this->id)->first()
            : null;
    }

    /** Roles held in the active business. */
    public function roles(?string $businessId = null): array
    {
        return $this->membership($businessId)?->roles ?? [];
    }

    public function hasAnyRole(array $roles, ?string $businessId = null): bool
    {
        $held = $this->roles($businessId);
        if (array_intersect($held, Role::superRoles())) {
            return true;
        }

        return (bool) array_intersect($held, $roles);
    }
}
