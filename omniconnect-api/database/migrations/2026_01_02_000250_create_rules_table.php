<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Automation rules (reference: rules). One row = trigger + filter conditions + one action.
 * Built-in rules (Welcome Message / Out of Office) are provisioned per business.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rules', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('name');
            // new-message | attribute-added | attribute-changed | customer-is-unresponsive | payment-received
            $table->string('trigger_type', 40);
            $table->uuid('attribute_key_id')->nullable()->index(); // attribute_keys (core) — no FK
            $table->json('filter_conditions')->nullable();
            $table->string('action_type', 40);
            $table->json('action_config')->nullable();
            $table->boolean('is_active')->default(false);
            $table->boolean('built_in')->default(false);
            $table->unsignedInteger('execution_count')->default(0);
            $table->timestamp('last_executed_at')->nullable();
            $table->timestamps();
            $table->unique(['business_id', 'name']);
            $table->index(['business_id', 'is_active', 'trigger_type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rules');
    }
};
