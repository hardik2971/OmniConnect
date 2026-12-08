<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shopify_orders', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->string('shop_domain');
            $table->string('shopify_order_id', 64);
            $table->string('order_number', 32)->nullable();
            $table->foreignUuid('contact_id')->nullable()->constrained('contacts')->nullOnDelete();
            $table->string('shopify_customer_id', 64)->nullable();
            $table->string('customer_name')->nullable();
            $table->string('customer_phone', 32)->nullable();
            $table->string('email')->nullable();
            $table->string('currency', 8)->nullable();
            $table->decimal('total_price', 12, 2)->nullable();
            $table->string('financial_status', 32)->nullable();
            $table->string('fulfillment_status', 32)->nullable();
            $table->string('payment_gateway', 128)->nullable();
            $table->string('checkout_token', 128)->nullable();
            $table->json('line_items')->nullable();
            $table->text('order_status_url')->nullable();
            $table->json('tracking')->nullable();
            $table->timestamp('confirmation_sent_at')->nullable();
            $table->timestamp('shipment_sent_at')->nullable();
            $table->timestamp('in_progress_sent_at')->nullable();
            $table->timestamp('on_hold_sent_at')->nullable();
            $table->timestamp('delivered_sent_at')->nullable();
            $table->timestamp('payment_pending_sent_at')->nullable();
            $table->timestamp('payment_received_sent_at')->nullable();
            $table->string('cod_status', 16)->nullable(); // pending | confirmed | cancelled
            $table->timestamp('cod_sent_at')->nullable();
            $table->timestamps();
            $table->unique(['business_id', 'shopify_order_id']);
            $table->index('shop_domain');
            $table->index('created_at');
        });

        Schema::create('shopify_abandoned_checkouts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->string('shop_domain');
            $table->string('checkout_token', 128);
            $table->string('checkout_id', 64)->nullable();
            $table->foreignUuid('contact_id')->nullable()->constrained('contacts')->nullOnDelete();
            $table->string('shopify_customer_id', 64)->nullable();
            $table->string('customer_name')->nullable();
            $table->string('customer_phone', 32)->nullable();
            $table->string('email')->nullable();
            $table->string('currency', 8)->nullable();
            $table->decimal('total_price', 12, 2)->nullable();
            $table->text('recovery_url')->nullable();
            $table->json('line_items')->nullable();
            $table->string('status', 16)->default('pending'); // pending | processing | recovered | completed | cancelled | failed
            $table->boolean('job_scheduled')->default(false);
            $table->timestamp('scheduled_for')->nullable();
            $table->boolean('marketing_opted_out')->default(false);
            $table->boolean('marketing_consent')->nullable();
            $table->timestamp('recovery_sent_at')->nullable();
            $table->timestamps();
            $table->unique(['business_id', 'checkout_token']);
            $table->index('shop_domain');
            $table->index('status');
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shopify_abandoned_checkouts');
        Schema::dropIfExists('shopify_orders');
    }
};
