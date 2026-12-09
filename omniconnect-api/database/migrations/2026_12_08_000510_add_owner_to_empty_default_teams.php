<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Data fix: the auto-created default "General" team used to start with no members, so chats routed
 * to it reached nobody. For every business whose DEFAULT team has no members, add the business
 * owner (only when the owner is still an active member of that business). Insert-only, idempotent:
 * teams that already have members are left untouched, and nothing is ever removed.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('teams') || ! Schema::hasTable('team_user') || ! Schema::hasColumn('teams', 'is_default')) {
            return;
        }

        DB::table('teams as t')
            ->join('businesses as b', 'b.id', '=', 't.business_id')
            ->join('business_user as bu', function ($j) {
                $j->on('bu.business_id', '=', 'b.id')->on('bu.user_id', '=', 'b.owner_user_id');
            })
            ->where('t.is_default', true)
            ->whereNotNull('b.owner_user_id')
            ->where('bu.is_active', true)
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('team_user as tu')->whereColumn('tu.team_id', 't.id'))
            ->select(['t.id as team_id', 'b.owner_user_id as user_id'])
            ->get()
            // Collected first: inserting while paging the same NOT EXISTS query would skip rows.
            ->chunk(500)
            ->each(function ($rows) {
                $now = now();
                DB::table('team_user')->insertOrIgnore($rows->map(fn ($r) => [
                    'id' => (string) Str::uuid(),
                    'team_id' => $r->team_id,
                    'user_id' => $r->user_id,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->values()->all());
            });
    }

    public function down(): void
    {
        // Data fix only; memberships added here are indistinguishable from manual ones, so keep them.
    }
};
