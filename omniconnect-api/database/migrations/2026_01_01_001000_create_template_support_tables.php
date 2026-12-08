<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Global template library (seeded) and per-template quick-reply button actions. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('template_catalog', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('slug', 120)->unique();
            $table->string('name');
            $table->string('category', 24)->index();
            $table->string('industry', 60)->index();
            $table->string('language', 10)->default('EN')->index();
            $table->json('header')->nullable();
            $table->text('body');
            $table->string('footer')->nullable();
            $table->json('buttons')->nullable();
            $table->json('samples')->nullable();
            $table->boolean('is_top')->default(false);
            $table->boolean('is_new')->default(false);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('message_template_button_actions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('message_template_id')->constrained('message_templates')->cascadeOnDelete();
            $table->unsignedSmallInteger('button_index');
            $table->string('button_text')->nullable();
            $table->string('payload', 64)->unique(); // tba_<uuid> sent as the quick-reply payload
            $table->string('action_type', 32); // start-chatbot | send-message | send-template-message
            $table->json('action_config')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('message_template_button_actions');
        Schema::dropIfExists('template_catalog');
    }
};
