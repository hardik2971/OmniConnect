<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Shopify: import past orders (sync state on the connection), order detail (addresses and totals),
 * and discount codes copied into the store. Every new column is nullable or defaulted, so stores
 * connected before keep working untouched.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shopify_connections', function (Blueprint $table) {
            $table->string('order_sync_status', 16)->default('idle'); // idle | running | failed
            $table->string('order_sync_error', 500)->nullable();
            $table->timestamp('order_sync_started_at')->nullable();
            $table->timestamp('order_sync_progress_at')->nullable();
            $table->unsignedInteger('order_sync_count')->default(0); // orders read in the current / last run
            $table->timestamp('orders_synced_at')->nullable();
        });

        Schema::table('shopify_orders', function (Blueprint $table) {
            $table->json('details')->nullable(); // totals breakdown, addresses, note, tags
            $table->timestamp('ordered_at')->nullable(); // when it was placed in Shopify (null on rows from before)
            $table->timestamp('cancelled_at')->nullable();
            $table->index(['business_id', 'ordered_at']);
        });

        Schema::table('discount_codes', function (Blueprint $table) {
            $table->string('shopify_discount_id', 128)->nullable(); // gid://shopify/DiscountCodeNode/…
            $table->string('shopify_error', 500)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('discount_codes', function (Blueprint $table) {
            $table->dropColumn(['shopify_discount_id', 'shopify_error']);
        });
        Schema::table('shopify_orders', function (Blueprint $table) {
            $table->dropIndex(['business_id', 'ordered_at']);
            $table->dropColumn(['details', 'ordered_at', 'cancelled_at']);
        });
        Schema::table('shopify_connections', function (Blueprint $table) {
            $table->dropColumn(['order_sync_status', 'order_sync_error', 'order_sync_started_at', 'order_sync_progress_at', 'order_sync_count', 'orders_synced_at']);
        });
    }
};
