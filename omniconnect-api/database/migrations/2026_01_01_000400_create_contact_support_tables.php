<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Contact attribute keys, contact sources and segment feedback. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attribute_keys', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->string('name');
            $table->string('type', 16)->default('text'); // text | number | date | dropdown | boolean
            $table->json('options')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['business_id', 'name']);
        });

        Schema::create('contact_sources', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->string('name');
            $table->string('normalized_name');
            $table->boolean('is_system')->default(false);
            $table->timestamps();
            $table->unique(['business_id', 'normalized_name']);
        });

        Schema::create('segment_feedback', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('message');
            $table->json('context')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('segment_feedback');
        Schema::dropIfExists('contact_sources');
        Schema::dropIfExists('attribute_keys');
    }
};
