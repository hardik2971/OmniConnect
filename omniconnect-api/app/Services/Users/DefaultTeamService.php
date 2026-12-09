<?php

namespace App\Services\Users;

use App\Models\Business;
use App\Models\Team;
use App\Models\TeamUser;
use App\Support\Tenant;

/**
 * Every business has exactly one default team (new inbound chats are routed to it). It is created
 * as "General" with the business owner as its first member, so routed chats always reach someone.
 */
class DefaultTeamService
{
    public const NAME = 'General';

    /** Makes sure $businessId has a default team; returns it. Safe to call repeatedly. */
    public function ensure(string $businessId, ?string $actorId = null): Team
    {
        return Tenant::run($businessId, function () use ($businessId, $actorId) {
            $default = Team::where('is_default', true)->orderBy('created_at')->first();
            if ($default) {
                return $default;
            }

            $first = Team::orderBy('created_at')->first();
            if ($first) {
                $first->update(['is_default' => true]);

                return $first;
            }

            $ownerId = Business::query()->whereKey($businessId)->value('owner_user_id');
            $team = Team::create([
                'name' => self::NAME,
                'description' => 'Default team for new conversations',
                'is_default' => true,
                'created_by' => $actorId ?? $ownerId,
            ]);
            if ($ownerId) {
                TeamUser::firstOrCreate(['team_id' => $team->id, 'user_id' => $ownerId]);
            }

            return $team;
        });
    }
}
