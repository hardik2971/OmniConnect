<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** WhatsApp Groups (Cloud API groups): groups, participants, messages, pins and join requests. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('groups', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->string('wa_group_id')->unique();
            $table->string('subject');
            $table->text('description')->nullable();
            $table->string('invite_link', 512)->nullable();
            $table->string('status', 16)->default('active'); // active | suspended | deleted
            $table->unsignedInteger('participant_count')->default(0);
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('last_message_at')->nullable();
            $table->timestamps();
            $table->index(['business_id', 'status']);
        });

        Schema::create('group_participants', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('group_id')->constrained('groups')->cascadeOnDelete();
            $table->string('wa_id', 32);
            $table->foreignUuid('contact_id')->nullable()->constrained('contacts')->nullOnDelete();
            $table->string('display_name')->nullable();
            $table->boolean('is_admin')->default(false);
            $table->string('status', 16)->default('pending'); // pending | joined | left | removed | rejected
            $table->timestamp('joined_at')->nullable();
            $table->timestamp('left_at')->nullable();
            $table->timestamps();
            $table->unique(['group_id', 'wa_id']);
        });

        Schema::create('group_messages', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('group_id')->constrained('groups')->cascadeOnDelete();
            $table->string('wamid')->nullable()->unique();
            $table->string('direction', 8); // in | out
            $table->string('type', 16)->default('text');
            $table->text('body')->nullable();
            $table->string('media_url', 1024)->nullable();
            $table->string('media_mime_type')->nullable();
            $table->text('caption')->nullable();
            $table->string('template_name')->nullable();
            $table->json('template_variables')->nullable();
            $table->string('sender_wa_id', 32)->nullable();
            $table->string('sender_name')->nullable();
            $table->foreignUuid('sent_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 16)->default('queued'); // queued | sent | delivered | read | failed
            $table->text('error_message')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();
            $table->index(['group_id', 'created_at']);
        });

        Schema::create('group_message_pins', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('group_id')->constrained('groups')->cascadeOnDelete();
            $table->foreignUuid('group_message_id')->unique()->constrained('group_messages')->cascadeOnDelete();
            $table->foreignUuid('pinned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('pinned_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
        });

        Schema::create('group_join_requests', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('group_id')->constrained('groups')->cascadeOnDelete();
            $table->string('join_request_id')->unique();
            $table->string('wa_id', 32);
            $table->string('display_name')->nullable();
            $table->string('status', 16)->default('pending'); // pending | approved | rejected
            $table->foreignUuid('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
            $table->index(['group_id', 'status']);
        });
    }

    public function down(): void
    {
        foreach (['group_join_requests', 'group_message_pins', 'group_messages', 'group_participants', 'groups'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
