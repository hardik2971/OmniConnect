<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** IP allow-list per public API token (addresses or CIDR ranges); null = any address. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('connector_api_tokens', function (Blueprint $table) {
            $table->json('allowed_ips')->nullable()->after('scopes');
        });
    }

    public function down(): void
    {
        Schema::table('connector_api_tokens', function (Blueprint $table) {
            $table->dropColumn('allowed_ips');
        });
    }
};
