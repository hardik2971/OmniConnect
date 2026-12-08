<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * WhatsApp Flows (Meta in-chat forms): the flow, its ordered screens, and each screen's ordered fields.
 * `meta_flow_id` / `meta_entry_screen_id` / `name` are read by the chatbot engine and catalog checkout.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_flows', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('name');
            $table->string('category', 100);
            // Meta flow categories (SIGN_UP, LEAD_GENERATION, …) sent when provisioning.
            $table->json('categories')->nullable();
            $table->string('status', 16)->default('draft'); // draft | published | deprecated
            // Hand-edited Flow JSON; null = generated from the screens/fields.
            $table->json('flow_json')->nullable();
            // Meta provisioning (set when published to / synced from Meta).
            $table->string('meta_flow_id')->nullable();
            $table->string('meta_flow_status', 50)->nullable();
            $table->string('meta_entry_screen_id')->nullable();
            $table->timestamp('meta_published_at')->nullable();
            $table->text('preview_url')->nullable();
            $table->timestamps();
            $table->index(['business_id', 'name']);
            $table->index(['business_id', 'status']);
            $table->index(['business_id', 'meta_flow_id']);
        });

        Schema::create('whatsapp_flow_screens', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('whatsapp_flow_id')->constrained('whatsapp_flows')->cascadeOnDelete();
            $table->string('title')->default('');
            $table->string('button_label')->default('');
            $table->unsignedInteger('position')->default(0);
            $table->timestamps();
        });

        Schema::create('whatsapp_flow_fields', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('whatsapp_flow_screen_id')->constrained('whatsapp_flow_screens')->cascadeOnDelete();
            // short-answer | paragraph | single-choice | multi-choice | large-heading | small-text | opt-in | date
            $table->string('type', 32);
            $table->string('label')->default('');
            $table->boolean('required')->default(false);
            $table->string('supporting_text')->nullable();
            $table->json('options')->nullable();
            $table->unsignedInteger('position')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_flow_fields');
        Schema::dropIfExists('whatsapp_flow_screens');
        Schema::dropIfExists('whatsapp_flows');
    }
};
