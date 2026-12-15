<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Ordinary phone calls answered or made by an AI voice bot through a Twilio number, and written-out WhatsApp calls. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('voice_bots', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->string('name');
            $table->string('voice', 64);
            $table->string('language', 10);
            $table->string('greeting', 500);
            $table->text('instructions');
            // Whose knowledge it answers from; empty = all knowledge of the workspace.
            $table->foreignUuid('ai_chatbot_id')->nullable()->constrained('ai_chatbots')->nullOnDelete();
            $table->string('transfer_number', 20)->nullable();
            $table->unsignedTinyInteger('max_minutes')->default(5);
            $table->boolean('is_active')->default(true);
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['business_id', 'created_at']);
        });

        Schema::create('phone_lines', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->string('number', 20);
            $table->string('name');
            $table->text('credentials')->nullable();
            $table->string('status', 16)->default('disconnected'); // connected | disconnected
            $table->foreignUuid('voice_bot_id')->nullable()->constrained('voice_bots')->nullOnDelete();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['business_id', 'number']);
            $table->index('number');
        });

        Schema::create('voice_campaigns', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->string('name');
            $table->foreignUuid('voice_bot_id')->nullable()->constrained('voice_bots')->nullOnDelete();
            $table->foreignUuid('phone_line_id')->nullable()->constrained('phone_lines')->nullOnDelete();
            $table->string('opening', 500);
            $table->text('goal')->nullable();
            $table->json('audience');
            $table->string('status', 16)->default('scheduled'); // scheduled | running | paused | finished | cancelled
            $table->string('last_error', 500)->nullable();
            $table->timestamp('scheduled_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->unsignedTinyInteger('calls_per_minute')->default(5);
            $table->string('call_from', 5)->default('10:00');
            $table->string('call_to', 5)->default('19:00');
            $table->json('call_days'); // 1 (Monday) to 7
            $table->unsignedTinyInteger('max_attempts')->default(2);
            $table->unsignedSmallInteger('retry_minutes')->default(60);
            $table->string('voicemail_text', 500)->nullable(); // empty = hang up
            $table->timestamp('consent_confirmed_at')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['status', 'scheduled_at']);
            $table->index(['business_id', 'created_at']);
        });

        Schema::create('voice_campaign_contacts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('voice_campaign_id')->constrained('voice_campaigns')->cascadeOnDelete();
            $table->foreignUuid('contact_id')->constrained('contacts')->cascadeOnDelete();
            // waiting | calling | answered | voicemail | no_answer | busy | failed | skipped
            $table->string('status', 16)->default('waiting');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('next_attempt_at')->nullable();
            $table->string('error', 500)->nullable();
            $table->timestamps();
            $table->unique(['voice_campaign_id', 'contact_id']);
            $table->index(['voice_campaign_id', 'status', 'next_attempt_at'], 'voice_campaign_contacts_due');
        });

        Schema::create('phone_calls', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('phone_line_id')->nullable()->constrained('phone_lines')->nullOnDelete();
            $table->foreignUuid('voice_bot_id')->nullable()->constrained('voice_bots')->nullOnDelete();
            $table->foreignUuid('voice_campaign_id')->nullable()->constrained('voice_campaigns')->nullOnDelete();
            $table->foreignUuid('voice_campaign_contact_id')->nullable()->constrained('voice_campaign_contacts')->nullOnDelete();
            $table->foreignUuid('contact_id')->nullable()->constrained('contacts')->nullOnDelete();
            $table->foreignUuid('user_id')->nullable()->constrained('users')->nullOnDelete(); // who started a test call
            $table->string('direction', 16); // inbound | outbound
            $table->string('from_number', 24);
            $table->string('to_number', 24);
            $table->string('external_id', 64)->nullable()->index();
            $table->string('status', 16)->default('calling'); // calling | in_progress | completed | voicemail | no_answer | busy | failed
            $table->string('end_reason', 24)->nullable(); // goodbye | silence | time_limit | transferred | transfer_missed | opted_out | trouble
            $table->string('error', 500)->nullable();
            $table->unsignedTinyInteger('silences')->default(0);
            $table->unsignedInteger('duration_seconds')->default(0);
            $table->timestamp('answered_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->timestamps();
            $table->index(['business_id', 'created_at']);
            $table->index(['voice_campaign_id', 'created_at']);
        });

        Schema::create('phone_call_turns', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('phone_call_id')->constrained('phone_calls')->cascadeOnDelete();
            $table->unsignedSmallInteger('position');
            $table->string('speaker', 8); // caller | bot
            $table->text('text');
            $table->boolean('is_ai')->default(false); // counts as an AI reply of the plan
            $table->timestamps();
            $table->unique(['phone_call_id', 'position']);
            $table->index(['business_id', 'is_ai', 'created_at']);
        });

        Schema::table('calls', function (Blueprint $table) {
            $table->string('transcript_status', 16)->nullable(); // working | ready | failed
            $table->json('transcript')->nullable(); // [{speaker: agent|customer, at, text}]
            $table->string('transcript_error', 255)->nullable();
        });

        Schema::table('businesses', function (Blueprint $table) {
            $table->boolean('call_transcripts_enabled')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('businesses', fn (Blueprint $table) => $table->dropColumn('call_transcripts_enabled'));
        Schema::table('calls', fn (Blueprint $table) => $table->dropColumn(['transcript_status', 'transcript', 'transcript_error']));
        foreach (['phone_call_turns', 'phone_calls', 'voice_campaign_contacts', 'voice_campaigns', 'phone_lines', 'voice_bots'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
