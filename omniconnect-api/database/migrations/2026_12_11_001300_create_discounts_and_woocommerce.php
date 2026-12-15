<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('discount_codes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->string('code', 32); // stored upper-case
            $table->string('type', 8); // percent | fixed
            $table->decimal('value', 12, 2);
            $table->string('currency', 8)->nullable(); // fixed amounts only
            $table->decimal('min_order_amount', 12, 2)->nullable();
            $table->unsignedInteger('max_uses')->nullable();
            $table->boolean('once_per_customer')->default(true);
            $table->timestamp('expires_at')->nullable();
            $table->boolean('is_active')->default(true);
            $table->string('woocommerce_coupon_id', 32)->nullable();
            $table->string('store_error', 500)->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['business_id', 'code']);
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->foreignUuid('discount_code_id')->nullable()->constrained('discount_codes')->nullOnDelete();
            $table->string('discount_code', 32)->nullable();
            $table->decimal('discount_amount', 12, 2)->nullable();
        });

        // The code this customer's next WhatsApp order gets.
        Schema::table('conversations', function (Blueprint $table) {
            $table->foreignUuid('discount_code_id')->nullable()->constrained('discount_codes')->nullOnDelete();
        });

        Schema::table('products', function (Blueprint $table) {
            $table->string('source', 16)->nullable(); // woocommerce; null = added here
            $table->string('external_id', 191)->nullable(); // "<store address>#<id in that store>"
            $table->string('product_url', 2048)->nullable();
            $table->timestamp('external_updated_at')->nullable();
            $table->timestamp('store_seen_at')->nullable();
            $table->unique(['business_id', 'external_id']);
        });

        Schema::create('woocommerce_connections', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->unique()->constrained('businesses')->cascadeOnDelete();
            $table->string('store_url', 255);
            $table->string('store_name')->nullable();
            $table->string('currency', 8)->nullable();
            $table->text('consumer_key_encrypted');
            $table->text('consumer_secret_encrypted');
            $table->text('webhook_secret_encrypted');
            $table->json('webhook_ids')->nullable(); // topic => id
            $table->boolean('order_messages')->default(false);
            $table->string('sync_status', 16)->default('idle'); // idle | running | failed
            $table->string('sync_error', 500)->nullable();
            $table->timestamp('sync_started_at')->nullable();
            $table->timestamp('sync_progress_at')->nullable();
            $table->timestamp('last_synced_at')->nullable();
            $table->foreignUuid('connected_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('woocommerce_orders', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->string('external_id', 191); // "<store address>#<id in that store>"
            $table->string('order_number', 32)->nullable();
            $table->foreignUuid('contact_id')->nullable()->constrained('contacts')->nullOnDelete();
            $table->string('customer_name')->nullable();
            $table->string('customer_phone', 32)->nullable();
            $table->string('email')->nullable();
            $table->string('currency', 8)->nullable();
            $table->decimal('total_price', 12, 2)->nullable();
            $table->decimal('discount_total', 12, 2)->nullable();
            $table->string('status', 32)->nullable();
            $table->string('payment_method', 128)->nullable();
            $table->json('line_items')->nullable();
            $table->json('messages_sent')->nullable(); // automation events already sent
            $table->timestamp('ordered_at')->nullable();
            $table->timestamp('external_updated_at')->nullable();
            $table->timestamps();
            $table->unique(['business_id', 'external_id']);
            $table->index(['business_id', 'ordered_at']);
            $table->index(['business_id', 'contact_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('woocommerce_orders');
        Schema::dropIfExists('woocommerce_connections');
        Schema::table('products', function (Blueprint $table) {
            $table->dropUnique(['business_id', 'external_id']);
            $table->dropColumn(['source', 'external_id', 'product_url', 'external_updated_at', 'store_seen_at']);
        });
        Schema::table('conversations', fn (Blueprint $table) => $table->dropConstrainedForeignId('discount_code_id'));
        Schema::table('orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('discount_code_id');
            $table->dropColumn(['discount_code', 'discount_amount']);
        });
        Schema::dropIfExists('discount_codes');
    }
};
