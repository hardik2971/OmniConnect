<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Unsubscribing from campaign mail only stops marketing email: email_opted_out is set by the unsubscribe link and
 * checked on the email channel only. allow_campaign (every channel) keeps its meaning.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contacts', function (Blueprint $table) {
            $table->boolean('email_opted_out')->default(false)->after('allow_campaign');
            $table->timestamp('email_opted_out_at')->nullable()->after('email_opted_out');
        });
    }

    public function down(): void
    {
        Schema::table('contacts', function (Blueprint $table) {
            $table->dropColumn(['email_opted_out', 'email_opted_out_at']);
        });
    }
};
