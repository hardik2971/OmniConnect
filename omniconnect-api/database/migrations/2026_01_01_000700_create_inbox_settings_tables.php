<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Business hours, per-user team-inbox settings and the knowledge base. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('business_hours', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->unique()->constrained('businesses')->cascadeOnDelete();
            $table->json('working_hours_config'); // { timezone, holiday_mode, days: { Monday: { open, ranges:[{from,to}] } } }
            $table->text('away_message')->nullable();
            $table->timestamps();
        });

        Schema::create('team_inbox_settings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->boolean('show_agent_name')->default(false);
            $table->boolean('show_typing_indicator')->default(false);
            $table->boolean('enable_whatsapp_call')->default(false);
            $table->string('call_request_language', 16)->default('English');
            $table->boolean('auto_assignment_enabled')->default(false);
            $table->timestamps();
            $table->unique(['business_id', 'user_id']);
        });

        Schema::create('knowledge_bases', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('name');
            $table->text('description')->nullable();
            $table->timestamps();
        });

        Schema::create('knowledge_base_categories', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('knowledge_base_id')->constrained('knowledge_bases')->cascadeOnDelete();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('name');
            $table->timestamps();
        });

        Schema::create('knowledge_base_entries', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('knowledge_base_id')->constrained('knowledge_bases')->cascadeOnDelete();
            $table->foreignUuid('category_id')->nullable()->constrained('knowledge_base_categories')->nullOnDelete();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('title')->nullable();
            $table->text('content');
            $table->string('source_type', 16)->default('manual'); // manual | message
            $table->uuid('source_message_id')->nullable();
            $table->uuid('source_conversation_id')->nullable();
            $table->string('message_type', 50)->nullable();
            $table->text('media_url')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['knowledge_base_entries', 'knowledge_base_categories', 'knowledge_bases', 'team_inbox_settings', 'business_hours'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
