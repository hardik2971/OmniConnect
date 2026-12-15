<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Website visitors are contacts without a WhatsApp number.
        Schema::table('contacts', function (Blueprint $table) {
            $table->string('phone', 20)->nullable()->change();
            $table->string('wa_id', 32)->nullable()->change();
        });

        Schema::table('conversations', function (Blueprint $table) {
            $table->softDeletes();
            $table->uuid('deleted_by')->nullable();
            // Messages and notes up to this moment belong to a chat that was deleted and stay hidden when it comes back.
            $table->timestamp('history_from', 6)->nullable();
        });

        Schema::create('chat_widgets', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->string('name', 100);
            $table->string('public_key', 40)->unique();
            $table->json('settings')->nullable();
            $table->json('allowed_domains')->nullable(); // empty = any website
            $table->boolean('is_active')->default(true);
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('chat_widget_visitors', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('chat_widget_id')->constrained('chat_widgets')->cascadeOnDelete();
            $table->foreignUuid('contact_id')->nullable()->constrained('contacts')->nullOnDelete();
            $table->string('token_hash', 64)->unique();
            $table->json('profile')->nullable(); // name, email, phone typed in the form, before the first message
            $table->string('page_url', 1024)->nullable();
            $table->timestamp('last_seen_at')->nullable()->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chat_widget_visitors');
        Schema::dropIfExists('chat_widgets');
        Schema::table('conversations', function (Blueprint $table) {
            $table->dropSoftDeletes();
            $table->dropColumn(['deleted_by', 'history_from']);
        });
        // contacts.phone and wa_id stay nullable: visitors saved meanwhile have no number.
    }
};
