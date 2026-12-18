<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Meta Instant Form leads: the forms we collect from, and the leads themselves next to the click-to-WhatsApp ones. */
return new class extends Migration
{
    public function up(): void
    {
        // A lead form on a Facebook Page whose leads come into this workspace (by webhook and by a regular check).
        Schema::create('meta_lead_forms', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->string('page_id', 40);
            $table->string('form_id', 40);
            $table->string('name', 200)->nullable();
            $table->boolean('webhook')->default(false); // the Page sends new leads to us at once
            $table->timestamp('leads_synced_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();
            $table->unique(['business_id', 'form_id']);
            $table->index('form_id');
        });

        // A form lead has no chat message, and may have no phone number (so no contact).
        Schema::table('ad_leads', function (Blueprint $table) {
            $table->uuid('message_id')->nullable()->change();
            $table->uuid('contact_id')->nullable()->change();
            $table->string('leadgen_id', 40)->nullable();
            $table->string('form_id', 40)->nullable();
            $table->string('name')->nullable();
            $table->string('email')->nullable();
            $table->string('phone', 32)->nullable();
            $table->json('answers')->nullable(); // [{ name, values[] }] as Meta gives them
            $table->unique(['business_id', 'leadgen_id']);
        });
    }

    public function down(): void
    {
        Schema::table('ad_leads', function (Blueprint $table) {
            $table->dropUnique(['business_id', 'leadgen_id']);
            $table->dropColumn(['leadgen_id', 'form_id', 'name', 'email', 'phone', 'answers']);
        });
        Schema::dropIfExists('meta_lead_forms');
    }
};
