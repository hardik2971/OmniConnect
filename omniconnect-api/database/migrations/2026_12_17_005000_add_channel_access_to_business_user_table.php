<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A teammate can be limited to some channels: "whatsapp", "webchat" and channel connection ids.
 * Null keeps every channel, so existing members are not affected.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('business_user', function (Blueprint $table) {
            $table->json('channel_access')->nullable()->after('roles');
        });
    }

    public function down(): void
    {
        Schema::table('business_user', function (Blueprint $table) {
            $table->dropColumn('channel_access');
        });
    }
};
