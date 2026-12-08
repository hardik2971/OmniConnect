<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Platform plan catalogue (global, not tenant-owned). One row per (plan_name, billing_cycle).
 * Amounts: `amount` in paise (INR, pre-tax), USD/EUR in cents for Creem.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subscription_plans', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('plan_name', 24); // starter | pro | enterprise
            $table->string('billing_cycle', 16); // monthly | annual
            $table->unsignedInteger('amount'); // paise
            $table->string('display_name', 120);
            $table->unsignedInteger('total_count')->default(12);
            $table->string('razorpay_plan_id')->nullable();
            $table->unsignedInteger('amount_usd_cents')->nullable();
            $table->unsignedInteger('amount_eur_cents')->nullable();
            $table->string('creem_product_id_usd')->nullable();
            $table->string('creem_product_id_eur')->nullable();
            $table->boolean('is_active')->default(true);
            $table->string('connector_api_limit_tier', 16)->nullable();
            $table->unsignedInteger('connector_monthly_api_call_limit')->nullable();
            $table->unsignedInteger('connector_rate_limit_window_seconds')->default(10);
            $table->unsignedInteger('connector_general_rate_limit')->nullable();
            $table->unsignedInteger('connector_contacts_rate_limit')->nullable();
            $table->unsignedInteger('connector_messages_read_rate_limit')->nullable();
            $table->unsignedInteger('connector_messages_send_rate_limit')->nullable();
            $table->unsignedInteger('connector_conversations_rate_limit')->nullable();
            $table->unsignedInteger('connector_templates_rate_limit')->nullable();
            $table->unsignedInteger('connector_campaigns_rate_limit')->nullable();
            $table->unsignedInteger('connector_analytics_rate_limit')->nullable();
            $table->unsignedInteger('connector_media_rate_limit')->nullable();
            $table->unsignedInteger('connector_operators_rate_limit')->nullable();
            $table->json('entitlements')->nullable();
            $table->json('feature_highlights')->nullable();
            $table->timestamps();
            $table->unique(['plan_name', 'billing_cycle']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subscription_plans');
    }
};
