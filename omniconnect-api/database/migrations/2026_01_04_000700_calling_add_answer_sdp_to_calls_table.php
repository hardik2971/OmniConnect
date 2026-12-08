<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * WhatsApp Business Calling media: the SDP answer Meta returns (via the `calls` webhook `connect` event) for a
 * business-initiated call. The browser applies it with setRemoteDescription; persisting it lets the agent's tab
 * pick it up by polling when realtime is unavailable. Cleared once the call ends (like offer_sdp).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('calls', function (Blueprint $table) {
            $table->text('answer_sdp')->nullable()->after('offer_sdp');
        });
    }

    public function down(): void
    {
        Schema::table('calls', function (Blueprint $table) {
            $table->dropColumn('answer_sdp');
        });
    }
};
