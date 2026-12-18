<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Voice flows: a bot flow with the "phone_call" trigger answers the phone lines linked to it, step by step.
 * Nothing changes for existing lines: bot_flow_id starts empty, so they keep their voice bot.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bot_flows', function (Blueprint $table) {
            // The voice a voice flow speaks with (Voices::ALL); a step can pick another one.
            $table->string('voice', 64)->nullable()->after('trigger_match');
        });

        Schema::table('bot_nodes', function (Blueprint $table) {
            // Settings of the voice steps (menu options, timeouts, number to transfer to…).
            $table->json('voice_settings')->nullable();
        });

        Schema::table('phone_lines', function (Blueprint $table) {
            $table->foreignUuid('bot_flow_id')->nullable()->after('voice_bot_id')->constrained('bot_flows')->nullOnDelete();
        });

        Schema::table('phone_calls', function (Blueprint $table) {
            $table->foreignUuid('bot_flow_id')->nullable()->after('voice_bot_id')->constrained('bot_flows')->nullOnDelete();
            // Where the call is in the flow, its variables and the path it took.
            $table->json('flow_state')->nullable();
            // A voicemail left in the flow: recording | completed | absent | failed | deleted.
            $table->string('voicemail_status', 16)->nullable();
            $table->string('voicemail_sid', 64)->nullable();
            $table->unsignedInteger('voicemail_seconds')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('phone_calls', function (Blueprint $table) {
            $table->dropConstrainedForeignId('bot_flow_id');
            $table->dropColumn(['flow_state', 'voicemail_status', 'voicemail_sid', 'voicemail_seconds']);
        });
        Schema::table('phone_lines', fn (Blueprint $table) => $table->dropConstrainedForeignId('bot_flow_id'));
        Schema::table('bot_nodes', fn (Blueprint $table) => $table->dropColumn('voice_settings'));
        Schema::table('bot_flows', fn (Blueprint $table) => $table->dropColumn('voice'));
    }
};
