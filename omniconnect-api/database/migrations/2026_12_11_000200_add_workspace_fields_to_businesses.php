<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Workspace settings. `business_category` is separate from `industry`, which mirrors the
 * WhatsApp business profile vertical and is overwritten by Meta syncs.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('businesses', function (Blueprint $table) {
            $table->string('team_size', 16)->nullable();
            $table->string('business_category', 32)->nullable();
            $table->string('crm_currency', 3)->nullable(); // null = INR
        });
    }

    public function down(): void
    {
        Schema::table('businesses', function (Blueprint $table) {
            $table->dropColumn(['team_size', 'business_category', 'crm_currency']);
        });
    }
};
