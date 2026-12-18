<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Safeguards for a workspace's own AI keys: monthly token and cost caps (overall and per provider), the prices
 * used to work out cost, and the warning threshold. Null (every existing row) means no limits.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_provider_settings', function (Blueprint $table) {
            $table->json('limits')->nullable()->after('feature_overrides');
        });
    }

    public function down(): void
    {
        Schema::table('ai_provider_settings', function (Blueprint $table) {
            $table->dropColumn('limits');
        });
    }
};
