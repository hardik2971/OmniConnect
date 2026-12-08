<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Branded click-tracking short links for template URL buttons (GET /api/v1/r/{code}) and their click log.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tracked_links', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('message_template_id')->constrained('message_templates')->cascadeOnDelete();
            $table->integer('button_index')->default(0);
            $table->string('short_code', 32)->unique();
            $table->text('destination_url');
            $table->unsignedInteger('click_count')->default(0);
            $table->timestamp('last_clicked_at')->nullable();
            $table->timestamps();
            $table->index(['message_template_id', 'button_index']);
        });

        Schema::create('tracked_link_clicks', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('tracked_link_id')->constrained('tracked_links')->cascadeOnDelete();
            $table->timestamp('clicked_at');
            $table->string('ip', 45)->nullable();
            $table->string('user_agent', 512)->nullable();
            $table->timestamps();
            $table->index(['tracked_link_id', 'clicked_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tracked_link_clicks');
        Schema::dropIfExists('tracked_links');
    }
};
