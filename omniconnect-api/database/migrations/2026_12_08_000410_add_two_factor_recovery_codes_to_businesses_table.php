<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Single-use two-step verification recovery codes (SHA-256 hashes, JSON array). Additive and nullable. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('businesses', 'two_factor_recovery_codes')) {
            Schema::table('businesses', function (Blueprint $table) {
                $table->text('two_factor_recovery_codes')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('businesses', 'two_factor_recovery_codes')) {
            Schema::table('businesses', function (Blueprint $table) {
                $table->dropColumn('two_factor_recovery_codes');
            });
        }
    }
};
