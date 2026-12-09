<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Commerce fields the Customer Platform needs (additive, nullable or defaulted, safe on existing rows):
 * - products: sale price, tracked stock, Meta retailer id, visibility, and the Meta catalog sync state;
 * - orders: shipping charge and where the order came from (WhatsApp catalog vs added manually);
 * - catalog_checkout_settings: the store currency used for products and orders.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            if (! Schema::hasColumn('products', 'sale_price')) {
                $table->decimal('sale_price', 10, 2)->nullable()->after('price');
            }
            if (! Schema::hasColumn('products', 'stock')) {
                $table->unsignedInteger('stock')->nullable()->after('sale_price');
            }
            if (! Schema::hasColumn('products', 'retailer_id')) {
                $table->string('retailer_id', 100)->nullable()->after('sku');
            }
            if (! Schema::hasColumn('products', 'is_active')) {
                $table->boolean('is_active')->default(true)->after('availability');
            }
            if (! Schema::hasColumn('products', 'meta_synced_at')) {
                $table->timestamp('meta_synced_at')->nullable();
            }
            if (! Schema::hasColumn('products', 'meta_sync_error')) {
                $table->text('meta_sync_error')->nullable();
            }
        });

        Schema::table('orders', function (Blueprint $table) {
            if (! Schema::hasColumn('orders', 'shipping_amount')) {
                $table->decimal('shipping_amount', 12, 2)->nullable()->after('total_amount');
            }
            if (! Schema::hasColumn('orders', 'source')) {
                $table->string('source', 16)->nullable()->after('status'); // whatsapp | manual (null = whatsapp)
            }
        });

        Schema::table('catalog_checkout_settings', function (Blueprint $table) {
            if (! Schema::hasColumn('catalog_checkout_settings', 'currency')) {
                $table->string('currency', 8)->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('catalog_checkout_settings', function (Blueprint $table) {
            if (Schema::hasColumn('catalog_checkout_settings', 'currency')) {
                $table->dropColumn('currency');
            }
        });
        Schema::table('orders', function (Blueprint $table) {
            foreach (['shipping_amount', 'source'] as $col) {
                if (Schema::hasColumn('orders', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
        Schema::table('products', function (Blueprint $table) {
            foreach (['sale_price', 'stock', 'retailer_id', 'is_active', 'meta_synced_at', 'meta_sync_error'] as $col) {
                if (Schema::hasColumn('products', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
