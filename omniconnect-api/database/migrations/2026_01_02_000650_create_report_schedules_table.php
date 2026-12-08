<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Scheduled e-mail reports (reference: inbox_report_schedules, call_report_schedules,
 * account_report_schedules). Weekly inbox/calls reports fire on report_day @ 09:00 in the
 * schedule's timezone; account reports fire daily/weekly/monthly @ 09:00 in the business timezone.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['inbox_report_schedules', 'call_report_schedules'] as $name) {
            Schema::create($name, function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
                $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->json('recipients');
                $table->string('report_day', 20); // monday … sunday
                $table->string('timezone', 100)->default('Asia/Kolkata');
                $table->boolean('is_active')->default(true)->index();
                $table->timestamp('last_sent_at')->nullable();
                $table->timestamp('next_run_at')->nullable()->index();
                $table->string('arm_token', 36)->nullable();
                $table->string('processing_week_key', 12)->nullable();
                $table->timestamp('processing_started_at')->nullable();
                $table->string('run_token', 36)->nullable();
                $table->timestamps();
                $table->softDeletes();
            });
        }

        Schema::create('account_report_schedules', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('repeat_every', 8); // day | week | month
            $table->string('report_day', 20)->nullable(); // only for week
            $table->json('recipients');
            $table->timestamp('last_sent_at')->nullable();
            $table->timestamp('next_sent_at')->nullable()->index();
            $table->boolean('is_active')->default(true)->index();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('account_report_schedules');
        Schema::dropIfExists('call_report_schedules');
        Schema::dropIfExists('inbox_report_schedules');
    }
};
