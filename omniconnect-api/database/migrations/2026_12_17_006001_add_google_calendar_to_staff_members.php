<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A staff member's own Google calendar, reached through the workspace's Google connection. Without one, the workspace
 * calendar is used as before. Appointments remember the calendar their event went to, so it can be moved or removed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('staff_members', function (Blueprint $table) {
            $table->string('google_calendar_id')->nullable();
            $table->string('google_calendar_access', 16)->nullable(); // owner | writer | reader | freeBusyReader | none — from the last check
            $table->timestamp('google_calendar_checked_at')->nullable();
        });
        Schema::table('appointments', function (Blueprint $table) {
            $table->string('google_calendar_id')->nullable(); // where its event is now; null = not added to Google
        });
        // Until now every event went to the main calendar of the workspace's Google account.
        DB::table('appointments')
            ->whereIn('business_id', DB::table('connected_accounts')->where('provider', 'google_calendar')->select('business_id'))
            ->update(['google_calendar_id' => 'primary']);
    }

    public function down(): void
    {
        Schema::table('appointments', function (Blueprint $table) {
            $table->dropColumn('google_calendar_id');
        });
        Schema::table('staff_members', function (Blueprint $table) {
            $table->dropColumn(['google_calendar_id', 'google_calendar_access', 'google_calendar_checked_at']);
        });
    }
};
