<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Public connector API: hashed bearer tokens, per-request audit logs, monthly usage
 * roll-ups and per-business custom limit overrides.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('connector_api_tokens', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('name');
            $table->string('token_prefix', 64); // non-secret display hint
            $table->string('token_hash', 64)->unique(); // sha256(raw token)
            $table->json('scopes');
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
            $table->index('business_id');
        });

        Schema::create('connector_api_logs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('connector_api_token_id')->nullable()->constrained('connector_api_tokens')->nullOnDelete();
            $table->string('method', 10)->nullable();
            $table->string('endpoint', 512)->nullable();
            $table->integer('status_code')->nullable();
            $table->string('ip_address', 64)->nullable();
            $table->string('user_agent', 512)->nullable();
            $table->integer('response_time_ms')->nullable();
            $table->text('error_message')->nullable();
            $table->text('request_body')->nullable();
            $table->text('response_summary')->nullable();
            $table->timestamps();
            $table->index(['business_id', 'created_at']);
        });

        Schema::create('connector_api_usages', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->uuid('connector_api_token_id')->nullable();
            $table->string('month_key', 7); // YYYY-MM (UTC)
            $table->string('limit_tier_snapshot', 16)->nullable();
            $table->unsignedInteger('monthly_limit_snapshot')->nullable();
            $table->unsignedInteger('total_calls')->default(0);
            $table->unsignedInteger('successful_calls')->default(0);
            $table->unsignedInteger('failed_calls')->default(0);
            $table->unsignedInteger('rate_limited_calls')->default(0);
            $table->timestamp('last_call_at')->nullable();
            $table->timestamps();
            $table->unique(['business_id', 'month_key']);
        });

        Schema::create('connector_api_business_limits', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->uuid('subscription_id')->nullable();
            $table->uuid('subscription_plan_id')->nullable();
            $table->string('limit_tier', 16)->default('custom'); // trial|starter|pro|enterprise|custom
            $table->unsignedInteger('monthly_api_call_limit');
            $table->unsignedInteger('rate_limit_window_seconds')->default(10);
            $table->unsignedInteger('general_rate_limit');
            $table->unsignedInteger('contacts_rate_limit');
            $table->unsignedInteger('messages_read_rate_limit');
            $table->unsignedInteger('messages_send_rate_limit');
            $table->unsignedInteger('conversations_rate_limit');
            $table->unsignedInteger('templates_rate_limit');
            $table->unsignedInteger('campaigns_rate_limit');
            $table->unsignedInteger('analytics_rate_limit');
            $table->unsignedInteger('media_rate_limit');
            $table->unsignedInteger('operators_rate_limit');
            $table->boolean('is_custom_override')->default(false);
            $table->timestamp('effective_from')->nullable();
            $table->timestamp('effective_until')->nullable();
            $table->timestamps();
            $table->index('business_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('connector_api_business_limits');
        Schema::dropIfExists('connector_api_usages');
        Schema::dropIfExists('connector_api_logs');
        Schema::dropIfExists('connector_api_tokens');
    }
};
