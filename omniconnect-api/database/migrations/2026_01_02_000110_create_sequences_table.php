<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sequences: rule-triggered multi-step journeys (text / template / media steps) per conversation.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sequences', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('name');
            $table->boolean('stop_on_reply')->default(true);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
            $table->index(['business_id', 'name']);
        });

        Schema::create('sequence_steps', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('sequence_id')->constrained('sequences')->cascadeOnDelete();
            $table->unsignedSmallInteger('sort_order');
            $table->boolean('is_enabled')->default(true);
            $table->string('step_type', 16); // text | template | image | video | sticker
            $table->uuid('text_material_id')->nullable()->index(); // core-owned text_materials
            $table->foreignUuid('message_template_id')->nullable()->constrained('message_templates')->nullOnDelete();
            $table->uuid('media_material_id')->nullable()->index(); // core-owned media_materials
            $table->string('template_language', 10)->nullable();
            $table->json('template_variables')->nullable();
            $table->unsignedInteger('delay_value')->default(0);
            $table->string('delay_unit', 10)->default('minutes');
            $table->string('send_between_start', 8)->nullable();
            $table->string('send_between_end', 8)->nullable();
            $table->json('days_of_week')->nullable();
            $table->timestamps();
            $table->index(['sequence_id', 'sort_order']);
        });

        Schema::create('sequence_recipients', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('sequence_id')->constrained('sequences')->cascadeOnDelete();
            $table->foreignUuid('contact_id')->constrained('contacts')->cascadeOnDelete();
            $table->foreignUuid('conversation_id')->constrained('conversations')->cascadeOnDelete();
            $table->string('status', 16)->default('active'); // active|completed|stopped|failed
            $table->unsignedSmallInteger('current_step_order')->default(1);
            $table->timestamp('next_send_at')->nullable();
            $table->string('stop_reason', 32)->nullable(); // customer_reply|manual|superseded|error
            $table->string('triggered_by_rule_id', 64)->nullable(); // source reference (rule log id, etc.)
            $table->timestamp('started_at')->nullable();
            $table->timestamp('stopped_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
            $table->index(['business_id', 'contact_id', 'status']);
            $table->index(['business_id', 'status', 'next_send_at']);
        });

        Schema::create('sequence_recipient_steps', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('sequence_recipient_id')->constrained('sequence_recipients')->cascadeOnDelete();
            $table->uuid('sequence_step_id')->index(); // steps are replaced on edit; history keeps the id
            $table->foreignUuid('message_id')->nullable()->constrained('messages')->nullOnDelete();
            $table->string('status', 16)->default('pending');
            $table->string('skip_reason')->nullable();
            $table->string('meta_message_id')->nullable();
            $table->string('error_code', 50)->nullable();
            $table->text('error_message')->nullable();
            $table->timestamp('scheduled_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->timestamps();
            $table->unique(['sequence_recipient_id', 'sequence_step_id'], 'seq_rcpt_steps_rcpt_step_unique');
        });
    }

    public function down(): void
    {
        foreach (['sequence_recipient_steps', 'sequence_recipients', 'sequence_steps', 'sequences'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
