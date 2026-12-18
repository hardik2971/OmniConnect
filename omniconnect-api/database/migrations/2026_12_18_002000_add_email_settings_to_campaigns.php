<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Campaign mail: the subject (and optionally an email template) a campaign uses on an email channel, and the channel
 * each drip step went out on (drips can now send on several channels).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('campaigns', function (Blueprint $table) {
            $table->string('email_subject', 255)->nullable()->after('message_body');
            $table->foreignUuid('email_template_id')->nullable()->after('email_subject')->constrained('email_templates')->nullOnDelete();
        });
        Schema::table('drip_recipient_messages', function (Blueprint $table) {
            $table->string('channel_type', 32)->nullable()->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('drip_recipient_messages', fn (Blueprint $table) => $table->dropColumn('channel_type'));
        Schema::table('campaigns', function (Blueprint $table) {
            $table->dropConstrainedForeignId('email_template_id');
            $table->dropColumn('email_subject');
        });
    }
};
