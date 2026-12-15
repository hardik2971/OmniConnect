<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Several AI bots with their own instructions and history, and knowledge read from files, web pages and sheets. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_chatbots', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('knowledge_base_id')->nullable()->constrained('knowledge_bases')->nullOnDelete(); // null = every base
            $table->string('name');
            $table->text('description')->nullable();
            $table->text('instructions')->nullable();
            $table->decimal('temperature', 3, 2)->default(0.3);
            $table->boolean('store_data_enabled')->default(false);
            $table->boolean('is_active')->default(true);
            $table->boolean('is_default')->default(false);
            $table->timestamps();
            $table->unique(['business_id', 'name']);
        });

        Schema::table('conversations', function (Blueprint $table) {
            $table->foreignUuid('ai_chatbot_id')->nullable()->constrained('ai_chatbots')->nullOnDelete();
        });
        Schema::table('bot_nodes', function (Blueprint $table) {
            $table->uuid('ai_chatbot_id')->nullable();
        });

        Schema::create('ai_chatbot_logs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('ai_chatbot_id')->nullable()->constrained('ai_chatbots')->cascadeOnDelete(); // null = no bot chosen
            $table->foreignUuid('conversation_id')->nullable()->constrained('conversations')->cascadeOnDelete();
            $table->string('status', 24); // replied | handed_off | limit_reached | no_knowledge | failed
            $table->text('question')->nullable();
            $table->text('answer')->nullable();
            $table->text('error')->nullable();
            $table->json('sources')->nullable();
            $table->string('model')->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->unsignedInteger('input_tokens')->nullable();
            $table->unsignedInteger('output_tokens')->nullable();
            $table->timestamps();
            $table->index(['business_id', 'ai_chatbot_id', 'created_at']);
            $table->index('created_at');
        });

        Schema::create('knowledge_sources', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('knowledge_base_id')->constrained('knowledge_bases')->cascadeOnDelete();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('type', 16); // file | url | google_sheet
            $table->string('name');
            $table->text('location'); // file name, page address or spreadsheet link
            $table->string('sheet_name')->nullable();
            $table->string('path')->nullable(); // private disk
            $table->string('status', 16)->default('pending'); // pending | indexed | failed
            $table->text('error')->nullable();
            $table->unsignedInteger('chunks_count')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamp('indexed_at')->nullable();
            $table->timestamps();
            $table->index(['knowledge_base_id', 'created_at']);
        });

        Schema::create('knowledge_chunks', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('knowledge_base_id')->constrained('knowledge_bases')->cascadeOnDelete();
            $table->foreignUuid('knowledge_source_id')->constrained('knowledge_sources')->cascadeOnDelete();
            $table->unsignedInteger('position');
            $table->text('content');
            $table->timestamps();
            $table->index(['knowledge_source_id', 'position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('knowledge_chunks');
        Schema::dropIfExists('knowledge_sources');
        Schema::dropIfExists('ai_chatbot_logs');
        Schema::table('bot_nodes', fn (Blueprint $table) => $table->dropColumn('ai_chatbot_id'));
        Schema::table('conversations', fn (Blueprint $table) => $table->dropConstrainedForeignId('ai_chatbot_id'));
        Schema::dropIfExists('ai_chatbots');
    }
};
