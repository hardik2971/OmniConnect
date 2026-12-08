<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Team inbox extras on top of the core messaging schema: per-user conversation pins,
 * multi-team routing, internal notes, id/timestamps on conversation tag links,
 * message pin expiry, default teams and business profile sync state.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('conversation_pins', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('conversation_id')->constrained('conversations')->cascadeOnDelete();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamp('pinned_at')->nullable();
            $table->timestamps();
            $table->unique(['conversation_id', 'user_id']);
        });

        Schema::create('conversation_teams', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('conversation_id')->constrained('conversations')->cascadeOnDelete();
            $table->foreignUuid('team_id')->constrained('teams')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['conversation_id', 'team_id']);
        });

        Schema::create('conversation_notes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('conversation_id')->constrained('conversations')->cascadeOnDelete();
            $table->foreignUuid('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('body');
            $table->timestamps();
            $table->index(['conversation_id', 'created_at']);
        });

        Schema::table('conversation_tag', function (Blueprint $table) {
            $table->uuid('id')->nullable()->unique();
            $table->timestamps();
        });

        Schema::table('messages', function (Blueprint $table) {
            $table->timestamp('pin_expires_at')->nullable();
        });

        Schema::table('conversations', function (Blueprint $table) {
            // true while no 24h service window is open; flipped by the window-expiry scheduler
            $table->boolean('is_expired')->default(true);
            $table->text('ai_summary')->nullable();
            $table->timestamp('ai_summary_generated_at')->nullable();
            $table->unsignedInteger('ai_summary_message_count')->default(0);
        });

        Schema::table('teams', function (Blueprint $table) {
            $table->boolean('is_default')->default(false);
            $table->uuid('created_by')->nullable();
        });

        Schema::table('businesses', function (Blueprint $table) {
            $table->string('business_address', 256)->nullable();
            $table->timestamp('logo_synced_at')->nullable();
            $table->string('logo_sync_error', 512)->nullable();
            $table->string('profile_sync_error', 512)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('businesses', fn (Blueprint $t) => $t->dropColumn(['business_address', 'logo_synced_at', 'logo_sync_error', 'profile_sync_error']));
        Schema::table('teams', fn (Blueprint $t) => $t->dropColumn(['is_default', 'created_by']));
        Schema::table('conversations', fn (Blueprint $t) => $t->dropColumn(['is_expired', 'ai_summary', 'ai_summary_generated_at', 'ai_summary_message_count']));
        Schema::table('messages', fn (Blueprint $t) => $t->dropColumn('pin_expires_at'));
        Schema::table('conversation_tag', function (Blueprint $t) {
            $t->dropUnique(['id']);
            $t->dropColumn(['id', 'created_at', 'updated_at']);
        });
        Schema::dropIfExists('conversation_notes');
        Schema::dropIfExists('conversation_teams');
        Schema::dropIfExists('conversation_pins');
    }
};
