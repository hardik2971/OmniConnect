<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Platform subscriptions (what a business pays us), their payments, and the processed
 * gateway webhook events (idempotency ledger).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subscriptions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->string('plan_name', 24);
            $table->string('billing_cycle', 16);
            $table->string('status', 16)->default('created'); // created|authenticated|active|paused|pending|halted|cancelled|expired|completed
            $table->string('provider', 16)->default('razorpay'); // razorpay | creem | shopify
            $table->string('currency', 10)->default('INR');
            $table->string('razorpay_subscription_id')->nullable()->unique();
            $table->string('razorpay_plan_id')->nullable();
            $table->string('creem_subscription_id')->nullable()->unique();
            $table->string('creem_customer_id')->nullable();
            $table->string('creem_checkout_id')->nullable()->index();
            $table->string('shopify_subscription_id')->nullable()->unique();
            $table->string('shopify_shop_domain')->nullable();
            $table->string('short_url', 512)->nullable();
            $table->timestamp('current_start')->nullable();
            $table->timestamp('current_end')->nullable();
            $table->timestamp('charge_at')->nullable();
            $table->unsignedInteger('quantity')->default(1);
            $table->unsignedInteger('total_count')->default(1);
            $table->unsignedInteger('paid_count')->default(0);
            $table->unsignedInteger('remaining_count')->default(0);
            $table->boolean('cancel_at_cycle_end')->default(false);
            $table->string('scheduled_billing_cycle', 16)->nullable();
            $table->uuid('replaces_subscription_id')->nullable()->index();
            $table->json('notes')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['business_id', 'status']);
        });

        Schema::create('subscription_payments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('subscription_id')->constrained('subscriptions')->cascadeOnDelete();
            $table->string('razorpay_payment_id')->nullable()->unique();
            $table->string('razorpay_invoice_id')->nullable();
            $table->string('razorpay_order_id')->nullable();
            $table->string('creem_transaction_id')->nullable()->unique();
            $table->unsignedBigInteger('amount'); // smallest unit of currency
            $table->string('currency', 10)->default('INR');
            $table->string('status', 16); // paid | failed | refunded
            $table->timestamp('payment_date')->nullable();
            $table->string('failure_reason', 512)->nullable();
            $table->timestamps();
            $table->index(['business_id', 'created_at']);
        });

        Schema::create('subscription_webhook_events', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('provider', 16); // razorpay | creem
            $table->string('event_id', 191);
            $table->string('event', 64)->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();
            $table->unique(['provider', 'event_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subscription_webhook_events');
        Schema::dropIfExists('subscription_payments');
        Schema::dropIfExists('subscriptions');
    }
};
