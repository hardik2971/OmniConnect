<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Campaigns on any connected channel with an ordered fallback list. A channel is "whatsapp" or a channel connection id.
 * The connection ids carry no foreign key on purpose: a removed connection must not turn a campaign into a WhatsApp one,
 * so a missing id stays and the campaign reports that channel as removed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('campaigns', function (Blueprint $table) {
            $table->uuid('channel_connection_id')->nullable()->after('channel');
            $table->json('fallback_channels')->nullable()->after('channel_connection_id');
            $table->unsignedInteger('fallback_after_minutes')->nullable()->after('fallback_channels');
            $table->uuid('media_upload_id')->nullable()->after('message_body');
        });

        Schema::table('campaign_contacts', function (Blueprint $table) {
            $table->string('channel', 36)->nullable()->after('status');
            $table->string('channel_type', 16)->nullable()->after('channel');
            $table->json('attempts')->nullable()->after('channel_type');
            $table->timestamp('fallback_due_at')->nullable()->after('failed_at')->index();
        });
    }

    public function down(): void
    {
        Schema::table('campaign_contacts', function (Blueprint $table) {
            $table->dropIndex(['fallback_due_at']);
            $table->dropColumn(['channel', 'channel_type', 'attempts', 'fallback_due_at']);
        });
        Schema::table('campaigns', function (Blueprint $table) {
            $table->dropColumn(['channel_connection_id', 'fallback_channels', 'fallback_after_minutes', 'media_upload_id']);
        });
    }
};
