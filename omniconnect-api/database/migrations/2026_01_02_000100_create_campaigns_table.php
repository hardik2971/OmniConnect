<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Campaigns (broadcast + drip): drip templates and their steps, campaigns, per-recipient
 * broadcast rows (campaign_contacts) and per-recipient drip journeys + step deliveries.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('drips', function (Blueprint $table) {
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

        Schema::create('drip_messages', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('drip_id')->constrained('drips')->cascadeOnDelete();
            $table->unsignedSmallInteger('sort_order');
            $table->boolean('is_enabled')->default(true);
            $table->foreignUuid('message_template_id')->nullable()->constrained('message_templates')->nullOnDelete();
            $table->string('template_language', 10)->nullable();
            $table->json('template_variables')->nullable();
            $table->unsignedInteger('delay_value')->default(0);
            $table->string('delay_unit', 10)->default('minutes'); // minutes | hours | days
            $table->string('send_between_start', 8)->nullable(); // HH:MM[:SS]
            $table->string('send_between_end', 8)->nullable();
            $table->json('days_of_week')->nullable(); // Sunday=1 … Saturday=7
            $table->timestamps();
            $table->index(['drip_id', 'sort_order']);
        });

        Schema::create('campaigns', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('name')->nullable();
            $table->string('channel', 16)->default('whatsapp');
            $table->string('campaign_type', 16)->default('single_send'); // single_send | drip
            $table->foreignUuid('drip_id')->nullable()->constrained('drips')->nullOnDelete();
            $table->string('audience_type', 24)->nullable(); // segment | contact_list | all_contacts | tags
            $table->foreignUuid('segment_id')->nullable()->constrained('segments')->nullOnDelete();
            $table->json('tag_ids')->nullable();
            $table->string('reach_method', 24)->nullable(); // template | session_message
            $table->foreignUuid('message_template_id')->nullable()->constrained('message_templates')->nullOnDelete();
            $table->string('template_language', 10)->nullable();
            $table->json('template_variables')->nullable();
            $table->text('message_body')->nullable();
            $table->string('schedule_type', 16)->nullable(); // send_now | scheduled
            $table->timestamp('scheduled_at')->nullable();
            $table->string('timezone', 64)->nullable();
            $table->string('status', 16)->default('draft'); // draft|scheduled|sending|sent|paused|cancelled|failed
            $table->timestamp('published_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->unsignedInteger('total_recipients')->default(0);
            $table->unsignedInteger('sent_count')->default(0);
            $table->unsignedInteger('delivered_count')->default(0);
            $table->unsignedInteger('read_count')->default(0);
            $table->unsignedInteger('failed_count')->default(0);
            $table->unsignedInteger('skipped_count')->default(0);
            $table->boolean('auto_retry_enabled')->default(false);
            $table->timestamp('auto_retry_until')->nullable();
            $table->boolean('sms_fallback_enabled')->default(false);
            $table->timestamps();
            $table->softDeletes();
            $table->index(['business_id', 'status']);
            $table->index(['status', 'scheduled_at']);
            $table->index(['business_id', 'created_at']);
        });

        Schema::create('campaign_contacts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('campaign_id')->constrained('campaigns')->cascadeOnDelete();
            $table->foreignUuid('contact_id')->constrained('contacts')->cascadeOnDelete();
            $table->foreignUuid('message_id')->nullable()->constrained('messages')->nullOnDelete();
            $table->string('status', 16)->default('pending'); // pending|queued|sent|delivered|read|failed|skipped
            $table->string('skip_reason')->nullable();
            $table->string('meta_message_id')->nullable()->index();
            $table->string('error_code', 50)->nullable();
            $table->text('error_message')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('read_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->timestamps();
            $table->unique(['campaign_id', 'contact_id']);
            $table->index(['campaign_id', 'status']);
            $table->index(['business_id', 'sent_at']);
        });

        Schema::create('drip_recipients', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('campaign_id')->constrained('campaigns')->cascadeOnDelete();
            $table->foreignUuid('contact_id')->constrained('contacts')->cascadeOnDelete();
            $table->foreignUuid('drip_id')->constrained('drips')->cascadeOnDelete();
            $table->string('status', 16)->default('active'); // active|completed|stopped|failed
            $table->unsignedSmallInteger('current_step_order')->default(1);
            $table->timestamp('next_send_at')->nullable();
            $table->string('stop_reason', 32)->nullable(); // customer_reply|manual|campaign_cancelled|error
            $table->timestamp('started_at')->nullable();
            $table->timestamp('stopped_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
            $table->unique(['campaign_id', 'contact_id']);
            $table->index(['business_id', 'status', 'next_send_at']);
            $table->index(['business_id', 'contact_id', 'status']);
        });

        Schema::create('drip_recipient_messages', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('drip_recipient_id')->constrained('drip_recipients')->cascadeOnDelete();
            $table->foreignUuid('drip_message_id')->constrained('drip_messages')->cascadeOnDelete();
            $table->foreignUuid('message_id')->nullable()->constrained('messages')->nullOnDelete();
            $table->string('status', 16)->default('pending');
            $table->string('skip_reason')->nullable();
            $table->string('meta_message_id')->nullable()->index();
            $table->string('error_code', 50)->nullable();
            $table->text('error_message')->nullable();
            $table->timestamp('scheduled_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('read_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->timestamps();
            $table->unique(['drip_recipient_id', 'drip_message_id'], 'drip_rcpt_msgs_rcpt_msg_unique');
            $table->index('status');
        });
    }

    public function down(): void
    {
        foreach (['drip_recipient_messages', 'drip_recipients', 'campaign_contacts', 'campaigns', 'drip_messages', 'drips'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
