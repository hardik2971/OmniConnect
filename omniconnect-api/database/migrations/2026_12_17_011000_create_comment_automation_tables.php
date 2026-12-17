<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Comment to DM: answers comments on Facebook Page and Instagram posts, in public and by private message.
        Schema::create('comment_rules', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->string('name', 150);
            $table->string('channel', 16); // facebook | instagram | both
            $table->foreignUuid('channel_connection_id')->nullable()->constrained('channel_connections')->nullOnDelete();
            $table->string('post_scope', 16)->default('all'); // all | selected
            $table->json('posts')->nullable();
            $table->string('trigger_type', 16)->default('keywords'); // any | keywords | ai_intent
            $table->json('keywords')->nullable();
            $table->string('match_type', 16)->default('contains'); // contains | exact
            $table->text('intent')->nullable();
            $table->boolean('like_comment')->default(false);
            $table->boolean('public_reply')->default(false);
            $table->json('public_replies')->nullable();
            $table->unsignedInteger('reply_index')->default(0);
            $table->boolean('send_dm')->default(true);
            $table->text('dm_text')->nullable();
            $table->string('follow_up', 16)->default('none'); // none | flow | ai_agent
            $table->foreignUuid('bot_flow_id')->nullable()->constrained('bot_flows')->nullOnDelete();
            $table->foreignUuid('ai_chatbot_id')->nullable()->constrained('ai_chatbots')->nullOnDelete();
            $table->boolean('once_per_post')->default(true);
            $table->unsignedInteger('cooldown_minutes')->default(0);
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('hits')->default(0);
            $table->unsignedInteger('replies_sent')->default(0);
            $table->unsignedInteger('replies_failed')->default(0);
            $table->unsignedInteger('dms_sent')->default(0);
            $table->unsignedInteger('dms_failed')->default(0);
            $table->timestamp('last_triggered_at')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['business_id', 'is_active']);
        });

        // Every comment seen while the workspace has a rule switched on, and what was done with it.
        Schema::create('comment_events', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('channel_connection_id')->constrained('channel_connections')->cascadeOnDelete();
            $table->foreignUuid('comment_rule_id')->nullable()->constrained('comment_rules')->nullOnDelete();
            $table->string('platform', 16); // facebook | instagram
            $table->string('comment_id', 120);
            $table->string('post_id', 120)->nullable();
            $table->string('parent_id', 120)->nullable();
            $table->string('author_id', 120);
            $table->string('author_name', 150)->nullable();
            $table->text('text')->nullable();
            $table->string('status', 16); // done | partial | failed | no_match | skipped
            $table->string('note', 255)->nullable();
            $table->json('actions')->nullable();
            $table->foreignUuid('conversation_id')->nullable()->constrained('conversations')->nullOnDelete();
            $table->string('follow_up_status', 16)->nullable(); // pending | started | failed
            $table->timestamps();
            $table->unique(['business_id', 'comment_id']);
            $table->index(['business_id', 'created_at']);
            $table->index(['comment_rule_id', 'author_id']);
            $table->index(['conversation_id', 'follow_up_status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('comment_events');
        Schema::dropIfExists('comment_rules');
    }
};
