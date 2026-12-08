<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shopify_settings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->unique()->constrained('businesses')->cascadeOnDelete();
            $table->boolean('order_confirmation_enabled')->default(true);
            $table->boolean('shipment_enabled')->default(true);
            $table->boolean('cod_enabled')->default(true);
            $table->boolean('abandoned_cart_enabled')->default(false);
            $table->boolean('order_in_progress_enabled')->default(false);
            $table->boolean('order_on_hold_enabled')->default(false);
            $table->boolean('order_delivered_enabled')->default(false);
            $table->boolean('payment_pending_enabled')->default(false);
            $table->boolean('payment_received_enabled')->default(false);
            $table->unsignedInteger('abandoned_cart_delay_minutes')->default(60);
            $table->timestamps();
        });

        Schema::create('shopify_automation_templates', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->string('event_key', 64);
            $table->string('mode', 16)->default('default'); // default | custom
            $table->string('template_name')->nullable();
            $table->json('variable_mapping')->nullable();
            $table->timestamps();
            $table->unique(['business_id', 'event_key']);
        });

        Schema::create('shopify_storefront_settings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->unique()->constrained('businesses')->cascadeOnDelete();
            $table->boolean('widget_enabled')->default(false);
            $table->string('whatsapp_phone', 32)->nullable();
            $table->string('greeting', 500)->nullable();
            $table->string('button_color', 16)->nullable()->default('#25D366');
            $table->boolean('popup_enabled')->default(false);
            $table->unsignedInteger('popup_delay_seconds')->default(5);
            $table->string('popup_heading')->nullable();
            $table->string('popup_body', 1000)->nullable();
            $table->string('script_tag_id', 64)->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shopify_storefront_settings');
        Schema::dropIfExists('shopify_automation_templates');
        Schema::dropIfExists('shopify_settings');
    }
};
