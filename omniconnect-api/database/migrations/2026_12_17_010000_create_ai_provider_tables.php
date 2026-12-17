<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A workspace's own AI provider keys (OpenAI, Anthropic, Gemini…), its choice of default provider/model
 * (with optional per-feature overrides), and a log of tokens used per AI call. A workspace with no rows
 * here keeps using the platform's AI key exactly as before.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_provider_keys', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->string('provider', 24); // AiProviderCatalog key
            $table->text('api_key'); // encrypted
            $table->string('key_last4', 8)->nullable();
            $table->boolean('is_enabled')->default(true);
            $table->string('default_model', 191)->nullable(); // the model used with this provider
            $table->json('models')->nullable(); // last list read from the provider
            $table->timestamp('models_fetched_at')->nullable();
            $table->timestamp('last_tested_at')->nullable();
            $table->boolean('last_test_ok')->nullable();
            $table->string('last_error', 500)->nullable();
            $table->timestamp('last_error_at')->nullable();
            $table->timestamps();
            $table->unique(['business_id', 'provider']);
        });

        Schema::create('ai_provider_settings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->unique()->constrained('businesses')->cascadeOnDelete();
            $table->string('default_provider', 24)->nullable(); // null = the platform's AI
            $table->json('feature_overrides')->nullable(); // {feature: {provider, model}}
            $table->timestamps();
        });

        Schema::create('ai_usage_logs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->string('provider', 24);
            $table->string('model', 191)->nullable();
            $table->string('feature', 32);
            $table->boolean('own_key')->default(false);
            $table->unsignedInteger('input_tokens')->nullable();
            $table->unsignedInteger('output_tokens')->nullable();
            $table->string('status', 8)->default('ok'); // ok | error
            $table->string('error', 500)->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->index(['business_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_usage_logs');
        Schema::dropIfExists('ai_provider_settings');
        Schema::dropIfExists('ai_provider_keys');
    }
};
