<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('phone_lines', function (Blueprint $table) {
            // Off for every existing number: nothing is recorded until someone switches it on.
            $table->boolean('record_calls')->default(false)->after('voice_bot_id');
        });

        Schema::table('phone_calls', function (Blueprint $table) {
            // recording | completed | absent | failed | deleted; null = not recorded.
            $table->string('recording_status', 16)->nullable()->after('error');
            $table->string('recording_sid', 64)->nullable()->after('recording_status');
            $table->unsignedInteger('recording_seconds')->nullable()->after('recording_sid');
            $table->index(['business_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::table('phone_calls', function (Blueprint $table) {
            $table->dropIndex(['business_id', 'status']);
            $table->dropColumn(['recording_status', 'recording_sid', 'recording_seconds']);
        });
        Schema::table('phone_lines', function (Blueprint $table) {
            $table->dropColumn('record_calls');
        });
    }
};
