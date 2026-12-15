<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Contact lifecycle stage, company, mute and free-form notes (existing contacts start as leads). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contacts', function (Blueprint $table) {
            $table->string('lifecycle_stage', 16)->default('lead'); // lead | opportunity | customer
            $table->string('company')->nullable();
            $table->timestamp('muted_at')->nullable();
            $table->index(['business_id', 'lifecycle_stage']);
        });

        Schema::create('contact_notes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('contact_id')->constrained('contacts')->cascadeOnDelete();
            $table->foreignUuid('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('body');
            $table->timestamps();
            $table->index(['contact_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('contact_notes');
        Schema::table('contacts', function (Blueprint $table) {
            // MySQL may use this index for the business_id foreign key; contacts has others starting with it.
            $table->dropIndex(['business_id', 'lifecycle_stage']);
            $table->dropColumn(['lifecycle_stage', 'company', 'muted_at']);
        });
    }
};
