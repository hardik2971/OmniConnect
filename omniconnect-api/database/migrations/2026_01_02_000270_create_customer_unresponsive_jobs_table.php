<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One follow-up per (customer-is-unresponsive rule, outgoing agent message). The row's
 * status is the source of truth; the delayed queue job only points at it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_unresponsive_jobs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('rule_id')->constrained('rules')->cascadeOnDelete();
            $table->foreignUuid('conversation_id')->constrained('conversations')->cascadeOnDelete();
            $table->foreignUuid('contact_id')->constrained('contacts')->cascadeOnDelete();
            $table->foreignUuid('outgoing_message_id')->constrained('messages')->cascadeOnDelete();
            $table->timestamp('outgoing_message_sent_at', 6);
            $table->string('status', 16)->default('pending'); // pending | processing | cancelled | executed | failed
            $table->timestamp('executed_at')->nullable();
            $table->timestamp('cancelled_at', 6)->nullable();
            $table->timestamps();
            $table->unique(['rule_id', 'outgoing_message_id'], 'uniq_cuj_rule_outgoing_message');
            $table->index(['business_id', 'conversation_id', 'status'], 'idx_cuj_business_conversation_status');
            $table->index(['contact_id', 'status'], 'idx_cuj_contact_status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_unresponsive_jobs');
    }
};
