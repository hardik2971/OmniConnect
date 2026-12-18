<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Exotel as a second provider for phone lines. Every existing line keeps working as before: provider starts as
 * "twilio" and the new columns start empty.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('phone_lines', function (Blueprint $table) {
            $table->string('provider', 16)->default('twilio')->after('number'); // twilio | exotel
            // Exotel lines: who incoming calls ring. {forward_numbers: [], forward_user_ids: [], business_hours_only: bool}
            $table->json('settings')->nullable()->after('record_calls');
        });

        Schema::table('phone_calls', function (Blueprint $table) {
            // Exotel gives the recording as an address, not an id; kept encrypted and only fetched by the server.
            $table->text('recording_url')->nullable()->after('recording_sid');
        });
    }

    public function down(): void
    {
        Schema::table('phone_calls', fn (Blueprint $table) => $table->dropColumn('recording_url'));
        Schema::table('phone_lines', fn (Blueprint $table) => $table->dropColumn(['provider', 'settings']));
    }
};
