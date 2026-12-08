<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Merchant-owned Creem: connection, payment requests (checkout / product), captured payments, webhook dedupe. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('creem_connections', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->unique()->constrained('businesses')->cascadeOnDelete();
            $table->string('mode', 8)->nullable(); // Live | Test
            $table->text('api_key_encrypted')->nullable();
            $table->text('webhook_secret_encrypted')->nullable();
            $table->string('currency', 3)->default('USD'); // USD | EUR
            $table->string('tax_mode', 16)->default('inclusive'); // inclusive | exclusive
            $table->json('tax_categories')->nullable();
            $table->json('container_products')->nullable(); // { category: { product_id, product_url } }
            $table->timestamp('last_checked_at')->nullable();
            $table->timestamp('last_webhook_at')->nullable();
            $table->text('last_webhook_error')->nullable();
            $table->timestamps();
        });

        Schema::create('creem_payment_requests', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->string('kind', 16); // qr_code | payment_link
            $table->string('status', 16)->default('active');
            $table->string('close_reason', 32)->nullable();
            $table->string('usage', 16)->default('single_use');
            $table->unsignedBigInteger('amount_cents')->nullable();
            $table->unsignedBigInteger('min_amount_cents')->nullable();
            $table->unsignedBigInteger('suggested_amount_cents')->nullable();
            $table->string('currency', 3)->default('USD');
            $table->string('tax_category', 32)->nullable();
            $table->string('name')->nullable();
            $table->string('description', 2048)->nullable();
            $table->string('source', 16);
            $table->foreignUuid('order_id')->nullable()->constrained('orders')->nullOnDelete();
            $table->foreignUuid('contact_id')->nullable()->constrained('contacts')->nullOnDelete();
            $table->foreignUuid('conversation_id')->nullable()->constrained('conversations')->nullOnDelete();
            $table->uuid('bot_session_id')->nullable()->index();
            $table->uuid('bot_node_id')->nullable();
            $table->uuid('rule_id')->nullable();
            $table->string('provider_checkout_id', 64)->nullable()->unique();
            $table->string('provider_product_id', 64)->nullable()->unique();
            $table->string('provider_order_id', 64)->nullable();
            $table->string('checkout_url', 1024)->nullable();
            $table->string('image_url', 512)->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->json('metadata')->nullable();
            $table->unsignedInteger('payments_count')->default(0);
            $table->unsignedBigInteger('amount_received_cents')->default(0);
            $table->timestamp('paid_at')->nullable();
            $table->uuid('message_id')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('last_error')->nullable();
            $table->timestamps();
            $table->index(['business_id', 'created_at']);
            $table->index(['status', 'expires_at']);
        });

        Schema::create('creem_payments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('creem_payment_request_id')->nullable()->constrained('creem_payment_requests')->nullOnDelete();
            $table->foreignUuid('order_id')->nullable()->constrained('orders')->nullOnDelete();
            $table->foreignUuid('contact_id')->nullable()->constrained('contacts')->nullOnDelete();
            $table->foreignUuid('conversation_id')->nullable()->constrained('conversations')->nullOnDelete();
            $table->string('creem_transaction_id', 64)->unique();
            $table->string('creem_order_id', 64)->nullable();
            $table->string('creem_checkout_id', 64)->nullable();
            $table->string('creem_customer_id', 64)->nullable();
            $table->unsignedBigInteger('amount_cents');
            $table->unsignedBigInteger('amount_paid_cents')->nullable();
            $table->unsignedBigInteger('tax_cents')->nullable();
            $table->unsignedBigInteger('discount_cents')->nullable();
            $table->string('currency', 3)->default('USD');
            $table->string('tax_country', 2)->nullable();
            $table->string('payer_email')->nullable();
            $table->string('payer_name')->nullable();
            $table->string('status', 24)->default('captured');
            $table->timestamp('captured_at')->nullable();
            $table->string('refund_id', 64)->nullable();
            $table->unsignedBigInteger('refunded_amount_cents')->default(0);
            $table->timestamp('refunded_at')->nullable();
            $table->timestamps();
            $table->index(['business_id', 'created_at']);
        });

        Schema::create('creem_webhook_events', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('event_id', 128)->unique();
            $table->string('event', 64);
            $table->foreignUuid('business_id')->nullable()->constrained('businesses')->cascadeOnDelete();
            $table->string('status', 16)->default('received');
            $table->text('error')->nullable();
            $table->json('payload');
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('creem_webhook_events');
        Schema::dropIfExists('creem_payments');
        Schema::dropIfExists('creem_payment_requests');
        Schema::dropIfExists('creem_connections');
    }
};
