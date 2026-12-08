<?php

namespace Database\Seeders\Growth;

use App\Models\Business;
use App\Models\BusinessUser;
use App\Services\Rules\BuiltInRules;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Log;

/**
 * Backfill: provision the built-in automation rules (Welcome Message / Out of Office, inactive)
 * for every business. Idempotent — existing rows and their edited replies are never touched.
 */
class BuiltInRuleSeeder extends Seeder
{
    public function run(BuiltInRules $builtIns): void
    {
        $created = 0;
        Business::query()->select(['id', 'owner_user_id'])->orderBy('created_at')->each(function (Business $business) use ($builtIns, &$created) {
            try {
                $ownerId = $business->owner_user_id
                    ?: BusinessUser::query()->where('business_id', $business->id)->orderBy('created_at')->value('user_id');
                $created += $builtIns->ensure($business->id, $ownerId);
            } catch (\Throwable $e) {
                Log::error('[Seed] built-in rules failed for business', ['business_id' => $business->id, 'error' => $e->getMessage()]);
            }
        });

        $this->command?->info("Built-in rules ensured ({$created} created).");
    }
}
