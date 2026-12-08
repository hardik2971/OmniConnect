<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Account-level chatbot settings: fallback message, inactivity timer, default flow. One row per business. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('chatbot_settings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->unique()->constrained('businesses')->cascadeOnDelete();
            $table->boolean('fallback_enabled')->default(false);
            $table->text('fallback_message')->nullable();
            $table->unsignedInteger('fallback_max_triggers')->default(3);
            $table->unsignedInteger('timer_minutes')->default(0); // 0 disables the inactivity timer
            $table->boolean('exit_notification_enabled')->default(false);
            $table->text('exit_notification_message')->nullable();
            $table->unsignedInteger('exit_notification_minutes_before')->default(5);
            // Flow started for an inbound message that matches no keyword (null = none).
            $table->foreignUuid('default_flow_id')->nullable()->constrained('bot_flows')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chatbot_settings');
    }
};
