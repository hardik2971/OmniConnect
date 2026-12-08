<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** WhatsApp catalog orders and their line items. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('orders', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('conversation_id')->nullable()->constrained('conversations')->nullOnDelete();
            $table->foreignUuid('contact_id')->nullable()->constrained('contacts')->nullOnDelete();
            $table->string('contact_name')->nullable();
            $table->string('contact_phone', 32)->nullable();
            $table->string('catalog_id', 64)->nullable();
            $table->decimal('total_amount', 12, 2)->nullable();
            $table->string('currency', 10)->nullable();
            $table->text('note')->nullable();
            $table->string('status', 16)->default('pending'); // pending | processing | completed | cancelled
            $table->string('payment_status', 16)->default('unpaid'); // unpaid | paid | refunded
            $table->string('payment_method', 16)->nullable(); // online | cod
            $table->text('shipping_address')->nullable();
            $table->string('checkout_state', 32)->nullable(); // awaiting_confirmation | awaiting_payment | awaiting_address | awaiting_chatbot_address
            $table->string('confirmation_message_id', 64)->nullable()->index();
            $table->string('payment_provider', 16)->nullable(); // razorpay | creem
            $table->uuid('payment_request_id')->nullable()->index();
            $table->uuid('creem_payment_request_id')->nullable()->index();
            $table->string('payment_link_id')->nullable();
            $table->string('payment_link_url', 1024)->nullable();
            $table->string('payment_reference')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->string('refund_id')->nullable();
            $table->timestamp('refunded_at')->nullable();
            $table->string('wamid')->nullable()->unique();
            $table->timestamp('ordered_at')->nullable();
            $table->timestamps();
            $table->index(['business_id', 'created_at']);
            $table->index(['business_id', 'checkout_state']);
        });

        Schema::create('order_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('order_id')->constrained('orders')->cascadeOnDelete();
            $table->string('retailer_id', 64);
            $table->string('name')->nullable();
            $table->unsignedInteger('quantity')->default(1);
            $table->decimal('price', 12, 2)->default(0);
            $table->string('currency', 10)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_items');
        Schema::dropIfExists('orders');
    }
};
