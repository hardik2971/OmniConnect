<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Workspace-wide team inbox rules (Settings › Inbox & chatbot): automatic assignment of new
 * customer chats, a per-member cap on open chats, and auto-solving silent chats.
 * Defaults are "off", so existing businesses behave exactly as before. New table only.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('inbox_settings')) {
            return;
        }
        Schema::create('inbox_settings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->unique()->constrained('businesses')->cascadeOnDelete();
            $table->string('auto_assign_mode', 20)->default('off'); // off | round_robin | least_busy
            $table->unsignedInteger('max_open_per_agent')->default(0); // 0 = no cap
            $table->unsignedInteger('auto_resolve_hours')->default(0); // 0 = never
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inbox_settings');
    }
};
