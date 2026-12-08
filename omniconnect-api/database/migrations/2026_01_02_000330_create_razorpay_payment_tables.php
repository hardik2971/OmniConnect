<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Merchant-owned Razorpay: connection, payment requests (QR / link), captured payments, webhook dedupe. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('razorpay_connections', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->unique()->constrained('businesses')->cascadeOnDelete();
            $table->string('mode', 8)->nullable(); // Live | Test
            $table->text('key_id_encrypted')->nullable();
            $table->text('key_secret_encrypted')->nullable();
            $table->text('webhook_secret_encrypted')->nullable();
            $table->boolean('qr_codes_enabled')->nullable();
            $table->timestamp('last_checked_at')->nullable();
            $table->timestamp('last_webhook_at')->nullable();
            $table->text('last_webhook_error')->nullable();
            $table->timestamps();
        });

        Schema::create('payment_requests', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->string('kind', 16); // qr_code | payment_link
            $table->string('provider_id', 64)->nullable()->unique();
            $table->string('status', 16)->default('active'); // active | paid | expired | cancelled
            $table->string('close_reason', 32)->nullable();
            $table->string('usage', 16)->default('single_use'); // single_use | multiple_use
            $table->unsignedBigInteger('amount_paise')->nullable();
            $table->string('currency', 10)->default('INR');
            $table->string('name')->nullable();
            $table->string('description', 2048)->nullable();
            $table->string('source', 16); // manual | order | bot | rule
            $table->foreignUuid('order_id')->nullable()->constrained('orders')->nullOnDelete();
            $table->foreignUuid('contact_id')->nullable()->constrained('contacts')->nullOnDelete();
            $table->foreignUuid('conversation_id')->nullable()->constrained('conversations')->nullOnDelete();
            $table->uuid('bot_session_id')->nullable()->index();
            $table->uuid('bot_node_id')->nullable();
            $table->uuid('rule_id')->nullable();
            $table->string('image_url', 512)->nullable();
            $table->string('short_url', 512)->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->json('notes')->nullable();
            $table->unsignedInteger('payments_count')->default(0);
            $table->unsignedBigInteger('amount_received_paise')->default(0);
            $table->timestamp('paid_at')->nullable();
            $table->uuid('message_id')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('last_error')->nullable();
            $table->timestamps();
            $table->index(['business_id', 'created_at']);
            $table->index(['status', 'expires_at']);
        });

        Schema::create('payments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('payment_request_id')->nullable()->constrained('payment_requests')->nullOnDelete();
            $table->foreignUuid('order_id')->nullable()->constrained('orders')->nullOnDelete();
            $table->foreignUuid('contact_id')->nullable()->constrained('contacts')->nullOnDelete();
            $table->foreignUuid('conversation_id')->nullable()->constrained('conversations')->nullOnDelete();
            $table->string('razorpay_payment_id', 64)->unique();
            $table->string('razorpay_order_id', 64)->nullable();
            $table->unsignedBigInteger('amount_paise');
            $table->string('currency', 10)->default('INR');
            $table->unsignedBigInteger('fee_paise')->nullable();
            $table->unsignedBigInteger('tax_paise')->nullable();
            $table->string('method', 32)->nullable();
            $table->string('vpa')->nullable();
            $table->string('payer_email')->nullable();
            $table->string('payer_contact', 32)->nullable();
            $table->string('status', 24)->default('captured'); // captured | partially_refunded | refunded | disputed
            $table->timestamp('captured_at')->nullable();
            $table->string('refund_id', 64)->nullable();
            $table->unsignedBigInteger('refunded_amount_paise')->default(0);
            $table->timestamp('refunded_at')->nullable();
            $table->timestamps();
            $table->index(['business_id', 'created_at']);
        });

        Schema::create('razorpay_webhook_events', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('event_id', 128)->unique();
            $table->string('event', 64);
            $table->foreignUuid('business_id')->nullable()->constrained('businesses')->cascadeOnDelete();
            $table->string('status', 16)->default('received'); // received | processed | ignored | failed
            $table->text('error')->nullable();
            $table->json('payload');
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('razorpay_webhook_events');
        Schema::dropIfExists('payments');
        Schema::dropIfExists('payment_requests');
        Schema::dropIfExists('razorpay_connections');
    }
};
