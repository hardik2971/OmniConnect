<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per authorized store. business_id is NULL while the store is authorized but
        // not yet claimed (OAuth finished on Shopify's side, merchant not signed in yet).
        Schema::create('shopify_connections', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->nullable()->unique()->constrained('businesses')->cascadeOnDelete();
            $table->string('shop_domain');
            $table->string('shop_id', 64)->nullable();
            $table->string('shop_name')->nullable();
            $table->string('shop_email')->nullable();
            $table->string('currency', 16)->nullable();
            $table->string('billing_currency', 16)->nullable();
            $table->text('access_token_encrypted')->nullable(); // encrypted cast
            $table->timestamp('access_token_expires_at')->nullable();
            $table->text('refresh_token_encrypted')->nullable(); // encrypted cast
            $table->timestamp('refresh_token_expires_at')->nullable();
            $table->text('scope')->nullable();
            $table->boolean('automations_exempt')->default(true);
            $table->timestamps();
            $table->index('shop_domain');
        });

        // Idempotency ledger for Shopify webhook deliveries (X-Shopify-Webhook-Id).
        Schema::create('shopify_webhook_receipts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('webhook_id', 128)->unique();
            $table->string('topic', 64)->nullable();
            $table->string('shop_domain')->nullable()->index();
            $table->timestamp('received_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shopify_webhook_receipts');
        Schema::dropIfExists('shopify_connections');
    }
};
