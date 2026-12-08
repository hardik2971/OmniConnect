<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Monthly automation-trigger counter per business (reference: automation_trigger_usages). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('automation_trigger_usages', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->string('month_key', 7); // YYYY-MM
            $table->unsignedInteger('count')->default(0);
            $table->timestamp('last_triggered_at')->nullable();
            $table->timestamps();
            $table->unique(['business_id', 'month_key'], 'uniq_automation_business_month');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('automation_trigger_usages');
    }
};
