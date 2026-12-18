<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A lead check that stops at its page limit goes on from where it stopped next time, instead of skipping the rest. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('meta_lead_forms', function (Blueprint $table) {
            $table->string('leads_cursor', 512)->nullable()->after('leads_synced_at'); // Meta's "after" cursor of an unfinished check
            $table->timestamp('leads_pass_started_at')->nullable()->after('leads_cursor'); // when that check began: the next watermark
        });
    }

    public function down(): void
    {
        Schema::table('meta_lead_forms', function (Blueprint $table) {
            $table->dropColumn(['leads_cursor', 'leads_pass_started_at']);
        });
    }
};
