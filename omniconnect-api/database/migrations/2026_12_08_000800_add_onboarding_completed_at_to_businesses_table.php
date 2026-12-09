<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * When the owner finished (or skipped) the first-run onboarding. Additive and nullable. Businesses that already
 * exist are backfilled as completed, so no current workspace is sent back through onboarding.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('businesses', 'onboarding_completed_at')) {
            Schema::table('businesses', function (Blueprint $table) {
                $table->timestamp('onboarding_completed_at')->nullable();
            });
            DB::table('businesses')->whereNull('onboarding_completed_at')
                ->update(['onboarding_completed_at' => DB::raw('COALESCE(created_at, CURRENT_TIMESTAMP)')]);
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('businesses', 'onboarding_completed_at')) {
            Schema::table('businesses', function (Blueprint $table) {
                $table->dropColumn('onboarding_completed_at');
            });
        }
    }
};
