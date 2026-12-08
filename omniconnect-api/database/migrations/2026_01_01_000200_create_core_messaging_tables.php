<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Shared core schema used by every module: teams, contacts, segments, templates,
 * conversations, messages and uploaded media. Feature tables reference these.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('teams', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->string('name', 100);
            $table->string('description')->nullable();
            $table->string('color', 16)->nullable();
            $table->timestamps();
            $table->unique(['business_id', 'name']);
        });

        Schema::create('team_user', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('team_id')->constrained('teams')->cascadeOnDelete();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['team_id', 'user_id']);
        });

        Schema::create('contacts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->string('name')->nullable();
            $table->string('country_code', 10)->nullable();
            $table->string('phone', 20); // national number, digits only
            $table->string('wa_id', 32); // full international number, digits only (WhatsApp id)
            $table->string('email')->nullable();
            $table->string('source', 100)->nullable();
            $table->json('attributes')->nullable(); // { attribute_key_name: value }
            $table->boolean('allow_campaign')->default(true);
            $table->boolean('is_blocked')->default(false);
            $table->timestamp('last_message_at')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['business_id', 'wa_id']);
            $table->index(['business_id', 'name']);
        });

        Schema::create('contact_tag', function (Blueprint $table) {
            $table->foreignUuid('contact_id')->constrained('contacts')->cascadeOnDelete();
            $table->foreignUuid('tag_id')->constrained('tags')->cascadeOnDelete();
            $table->primary(['contact_id', 'tag_id']);
        });

        Schema::create('segments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->string('name');
            $table->string('description')->nullable();
            $table->string('type', 16)->default('dynamic'); // dynamic (filters) | static (fixed list)
            $table->string('match', 3)->default('all'); // all | any
            $table->json('filters')->nullable(); // [{ field, operator, value }]
            $table->unsignedInteger('contacts_count')->default(0);
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('segment_contacts', function (Blueprint $table) {
            $table->foreignUuid('segment_id')->constrained('segments')->cascadeOnDelete();
            $table->foreignUuid('contact_id')->constrained('contacts')->cascadeOnDelete();
            $table->boolean('excluded')->default(false);
            $table->timestamps();
            $table->primary(['segment_id', 'contact_id']);
        });

        Schema::create('message_templates', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->string('meta_template_id')->nullable()->index();
            $table->string('name');
            $table->string('language', 10)->default('en');
            $table->string('category', 24); // MARKETING | UTILITY | AUTHENTICATION
            $table->string('status', 24)->default('DRAFT'); // DRAFT | PENDING | APPROVED | REJECTED | PAUSED | DISABLED
            $table->string('rejected_reason')->nullable();
            $table->json('components'); // Meta components array (HEADER/BODY/FOOTER/BUTTONS)
            $table->string('parameter_format', 16)->default('positional'); // positional | named
            $table->boolean('click_tracking_enabled')->default(false);
            $table->timestamp('synced_at')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['business_id', 'name', 'language']);
        });

        Schema::create('media_uploads', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->string('disk', 32)->default('public');
            $table->string('path', 512);
            $table->string('url', 1024)->nullable();
            $table->string('original_name')->nullable();
            $table->string('mime_type', 128)->nullable();
            $table->string('media_type', 16); // image | video | audio | document | sticker
            $table->unsignedBigInteger('size')->default(0);
            $table->string('meta_media_id')->nullable(); // id on Meta's side once uploaded/received
            $table->foreignUuid('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('conversations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('contact_id')->constrained('contacts')->cascadeOnDelete();
            $table->string('channel', 16)->default('whatsapp');
            $table->string('status', 16)->default('open'); // open | pending | resolved | closed
            $table->foreignUuid('assignee_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('team_id')->nullable()->constrained('teams')->nullOnDelete();
            $table->boolean('is_bot_active')->default(false);
            $table->boolean('ai_agent_active')->default(false);
            $table->boolean('is_favorite')->default(false);
            $table->unsignedInteger('unread_count')->default(0);
            $table->string('last_message_preview', 255)->nullable();
            $table->timestamp('last_message_at')->nullable()->index();
            $table->timestamp('last_inbound_at')->nullable(); // drives the 24h customer-service window
            $table->timestamp('window_expires_at')->nullable();
            $table->timestamp('assigned_at')->nullable();
            $table->timestamp('first_response_at')->nullable();
            $table->uuid('first_response_by')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->uuid('resolved_by')->nullable();
            $table->timestamps();
            $table->unique(['business_id', 'contact_id', 'channel']);
            $table->index(['business_id', 'status', 'last_message_at']);
        });

        Schema::create('conversation_tag', function (Blueprint $table) {
            $table->foreignUuid('conversation_id')->constrained('conversations')->cascadeOnDelete();
            $table->foreignUuid('tag_id')->constrained('tags')->cascadeOnDelete();
            $table->primary(['conversation_id', 'tag_id']);
        });

        Schema::create('messages', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('conversation_id')->constrained('conversations')->cascadeOnDelete();
            $table->string('wamid')->nullable()->index(); // WhatsApp message id
            $table->string('client_message_id', 64)->nullable(); // idempotency key from the UI
            $table->string('direction', 8); // inbound | outbound
            $table->string('type', 24); // text | image | video | audio | document | sticker | location | contacts | interactive | template | reaction | system | order | button
            $table->text('text')->nullable();
            $table->foreignUuid('media_id')->nullable()->constrained('media_uploads')->nullOnDelete();
            $table->foreignUuid('template_id')->nullable()->constrained('message_templates')->nullOnDelete();
            $table->json('payload')->nullable(); // type-specific body: template components, interactive, location, contacts, order…
            $table->json('reactions')->nullable();
            $table->string('reply_to_wamid')->nullable();
            $table->uuid('sender_id')->nullable(); // user id for agents
            $table->string('sender_type', 16)->default('contact'); // contact | user | bot | ai | campaign | system | api
            $table->string('status', 16)->default('pending'); // pending | sent | delivered | read | failed | received
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('read_at')->nullable();
            $table->string('error_code', 32)->nullable();
            $table->text('error_message')->nullable();
            $table->timestamp('pinned_at')->nullable();
            $table->uuid('pinned_by')->nullable();
            $table->timestamps(6);
            $table->index(['conversation_id', 'created_at']);
            $table->unique(['business_id', 'client_message_id']);
        });
    }

    public function down(): void
    {
        foreach (['messages', 'conversation_tag', 'conversations', 'media_uploads', 'message_templates',
            'segment_contacts', 'segments', 'contact_tag', 'contacts', 'team_user', 'teams'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
