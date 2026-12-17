<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // An email address can be longer than the 64 characters a bot id or phone number needs.
        Schema::table('channel_connections', function (Blueprint $table) {
            $table->string('external_id', 191)->change();
            // Email: where reading the mailbox stopped (uidvalidity, last_uid, last_polled_at). Never sent to the browser.
            $table->json('sync_state')->nullable();
        });
        Schema::table('channel_identities', function (Blueprint $table) {
            $table->string('external_id', 191)->change();
        });

        // Email templates made with the block builder (title, text, image, button, divider, footer).
        Schema::create('email_templates', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->string('name', 100);
            $table->string('subject', 255);
            $table->string('category', 24)->nullable(); // marketing | utility
            $table->json('blocks');
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['business_id', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('email_templates');
        Schema::table('channel_connections', fn (Blueprint $t) => $t->dropColumn('sync_state'));
    }
};
