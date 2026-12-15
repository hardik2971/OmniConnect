<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Quick-reply usage counts, pausable API keys and webhook delivery latency. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('canned_responses', function (Blueprint $table) {
            $table->unsignedInteger('usage_count')->default(0);
            $table->timestamp('last_used_at')->nullable();
        });
        Schema::table('connector_api_tokens', function (Blueprint $table) {
            $table->boolean('is_active')->default(true);
        });
        Schema::table('connector_webhook_logs', function (Blueprint $table) {
            $table->unsignedInteger('response_time_ms')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('canned_responses', fn (Blueprint $table) => $table->dropColumn(['usage_count', 'last_used_at']));
        Schema::table('connector_api_tokens', fn (Blueprint $table) => $table->dropColumn('is_active'));
        Schema::table('connector_webhook_logs', fn (Blueprint $table) => $table->dropColumn('response_time_ms'));
    }
};
