<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Optional display name for outgoing webhooks (Connectors → Webhooks). Additive, nullable. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('connector_webhooks', 'name')) {
            Schema::table('connector_webhooks', function (Blueprint $table) {
                $table->string('name', 255)->nullable()->after('created_by');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('connector_webhooks', 'name')) {
            Schema::table('connector_webhooks', function (Blueprint $table) {
                $table->dropColumn('name');
            });
        }
    }
};
