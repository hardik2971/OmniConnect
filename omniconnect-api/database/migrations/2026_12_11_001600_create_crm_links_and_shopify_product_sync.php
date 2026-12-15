<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('crm_contact_links', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->string('provider', 32);
            $table->foreignUuid('contact_id')->constrained('contacts')->cascadeOnDelete();
            $table->string('external_id', 64);
            $table->string('synced_hash', 64)->nullable(); // what was last sent, to skip contacts that didn't change
            $table->timestamps();
            $table->unique(['provider', 'contact_id']);
            $table->unique(['business_id', 'provider', 'external_id'], 'crm_links_external_unique');
        });

        Schema::table('shopify_connections', function (Blueprint $table) {
            $table->string('product_sync_status', 16)->default('idle');
            $table->string('product_sync_error', 500)->nullable();
            $table->timestamp('product_sync_started_at')->nullable();
            $table->timestamp('product_sync_progress_at')->nullable();
            $table->timestamp('products_synced_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('shopify_connections', function (Blueprint $table) {
            $table->dropColumn(['product_sync_status', 'product_sync_error', 'product_sync_started_at', 'product_sync_progress_at', 'products_synced_at']);
        });
        Schema::dropIfExists('crm_contact_links');
    }
};
