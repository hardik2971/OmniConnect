<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Staff directory, public booking links and appointments (times are stored in UTC). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('staff_members', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('name');
            $table->string('designation', 120)->nullable();
            $table->string('email')->nullable();
            $table->string('phone', 32)->nullable();
            $table->string('color', 16)->default('green');
            $table->boolean('is_active')->default(true);
            $table->string('timezone', 64)->nullable(); // null = workspace timezone
            $table->json('working_hours'); // [{day, enabled, start, end}]
            $table->timestamps();
            $table->unique(['business_id', 'user_id']);
        });

        Schema::create('scheduling_links', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->string('name');
            $table->string('slug', 80)->unique(); // public, part of the booking URL
            $table->string('description', 1000)->nullable();
            $table->unsignedSmallInteger('duration_minutes')->default(30);
            $table->unsignedSmallInteger('buffer_minutes')->default(0);
            $table->unsignedInteger('min_notice_minutes')->default(60);
            $table->unsignedSmallInteger('max_days_ahead')->default(30);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('scheduling_link_staff', function (Blueprint $table) {
            $table->foreignUuid('scheduling_link_id')->constrained('scheduling_links')->cascadeOnDelete();
            $table->foreignUuid('staff_member_id')->constrained('staff_members')->cascadeOnDelete();
            $table->primary(['scheduling_link_id', 'staff_member_id']);
        });

        Schema::create('appointments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('contact_id')->constrained('contacts')->cascadeOnDelete();
            $table->foreignUuid('staff_member_id')->nullable()->constrained('staff_members')->nullOnDelete();
            $table->foreignUuid('scheduling_link_id')->nullable()->constrained('scheduling_links')->nullOnDelete();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('starts_at');
            $table->dateTime('ends_at');
            $table->dateTime('busy_until'); // ends_at plus the link's buffer; used for overlap checks
            $table->string('timezone', 64);
            $table->string('status', 16)->default('scheduled'); // scheduled | completed | cancelled | no_show
            $table->string('source', 8)->default('manual'); // manual | link
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->index(['business_id', 'starts_at']);
            $table->index(['staff_member_id', 'starts_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('appointments');
        Schema::dropIfExists('scheduling_link_staff');
        Schema::dropIfExists('scheduling_links');
        Schema::dropIfExists('staff_members');
    }
};
