<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Automatic campaign retries: how often a delivery has been retried, and an index to find the due ones. */
return new class extends Migration
{
    private const TABLES = ['campaign_contacts', 'drip_recipient_messages'];

    public function up(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->unsignedTinyInteger('retry_count')->default(0)->after('failed_at');
                $table->index(['status', 'failed_at']);
            });
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropIndex(['status', 'failed_at']);
                $table->dropColumn('retry_count');
            });
        }
    }
};
