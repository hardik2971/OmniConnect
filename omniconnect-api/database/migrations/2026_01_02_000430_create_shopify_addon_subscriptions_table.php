<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The "Shopify automations" add-on: a recurring app charge on the store's own Shopify bill.
        Schema::create('shopify_addon_subscriptions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->string('shop_domain');
            $table->string('shopify_charge_id')->nullable()->unique();
            $table->string('status', 16)->default('pending'); // pending | active | frozen | cancelled | declined | expired
            $table->decimal('price_amount', 10, 2);
            $table->string('currency', 8);
            $table->boolean('is_test')->default(false);
            $table->text('confirmation_url')->nullable();
            $table->timestamp('current_period_end')->nullable();
            $table->timestamp('activated_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->timestamps();
            $table->index(['shop_domain', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shopify_addon_subscriptions');
    }
};
