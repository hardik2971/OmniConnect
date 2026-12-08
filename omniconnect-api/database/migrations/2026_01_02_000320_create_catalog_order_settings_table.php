<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Catalog-order automation toggles, per-event template config and checkout settings (one row per business). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('catalog_order_settings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->unique()->constrained('businesses')->cascadeOnDelete();
            $table->boolean('order_placed_enabled')->default(true);
            $table->boolean('order_processing_enabled')->default(false);
            $table->boolean('order_completed_enabled')->default(false);
            $table->boolean('order_cancelled_enabled')->default(false);
            $table->boolean('payment_link_enabled')->default(true);
            $table->boolean('payment_received_enabled')->default(true);
            $table->boolean('refund_enabled')->default(true);
            $table->timestamps();
        });

        Schema::create('catalog_order_automation_templates', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->string('event_key', 64);
            $table->string('mode', 16)->default('default'); // default | custom
            $table->string('template_name')->nullable();
            $table->json('variable_mapping')->nullable();
            $table->timestamps();
            $table->unique(['business_id', 'event_key'], 'uniq_catalog_order_automation_template');
        });

        Schema::create('catalog_checkout_settings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->unique()->constrained('businesses')->cascadeOnDelete();
            $table->boolean('online_enabled')->default(true);
            $table->boolean('cod_enabled')->default(false);
            $table->boolean('auto_send_payment_link')->default(false);
            $table->boolean('collect_address')->default(true);
            $table->string('address_capture_method', 16)->default('whatsapp_flow'); // whatsapp_flow | chatbot | text
            $table->string('address_flow_id', 64)->nullable();
            $table->string('address_bot_flow_id', 64)->nullable();
            $table->boolean('cod_confirmation_required')->default(true);
            $table->decimal('cod_max_amount', 12, 2)->nullable();
            $table->unsignedInteger('payment_link_expiry_hours')->nullable();
            $table->string('online_collection_method', 16)->default('payment_link'); // payment_link | qr_code
            $table->string('online_payment_provider', 16)->default('razorpay'); // razorpay | creem
            // The built-in "Delivery address" WhatsApp Flow provisioned on Meta for this business.
            $table->string('default_address_flow_meta_id', 64)->nullable();
            $table->string('default_address_flow_status', 16)->nullable(); // draft | published
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('catalog_checkout_settings');
        Schema::dropIfExists('catalog_order_automation_templates');
        Schema::dropIfExists('catalog_order_settings');
    }
};
