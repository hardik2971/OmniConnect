<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Global (not business-scoped) chatbot starter-template library, seeded by ChatbotTemplateSeeder. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('chatbot_templates', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('slug', 120)->unique();
            $table->string('name');
            $table->text('description')->nullable();
            $table->json('industry');
            $table->string('metrics')->default('');
            $table->string('category', 40)->index();
            $table->string('language', 20)->default('english')->index();
            $table->json('flow'); // { nodes: [...], edges: [...] } stored verbatim
            $table->integer('sort_order')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chatbot_templates');
    }
};
