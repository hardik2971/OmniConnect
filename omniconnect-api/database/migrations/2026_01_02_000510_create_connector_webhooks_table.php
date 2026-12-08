<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Outgoing (customer-configured) webhooks + their delivery log. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('connector_webhooks', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('url');
            $table->string('status', 16)->default('disabled'); // enabled | disabled
            $table->json('event_types');
            $table->text('secret')->nullable(); // encrypted cast — HMAC signing key
            $table->timestamps();
            $table->index(['business_id', 'status']);
        });

        Schema::create('connector_webhook_logs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('connector_webhook_id')->nullable()->constrained('connector_webhooks')->nullOnDelete();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('url');
            $table->string('event_type', 48)->index();
            $table->integer('status_code')->nullable();
            $table->unsignedInteger('retries_count')->default(0);
            $table->json('request_payload')->nullable();
            $table->text('response_body')->nullable();
            $table->timestamp('last_attempt_at')->nullable();
            $table->timestamps();
            $table->index(['business_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('connector_webhook_logs');
        Schema::dropIfExists('connector_webhooks');
    }
};
