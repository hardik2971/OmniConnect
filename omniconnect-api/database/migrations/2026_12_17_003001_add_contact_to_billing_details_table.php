<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Where invoices are emailed, and a phone for billing questions. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('billing_details', function (Blueprint $table) {
            $table->string('billing_email')->nullable()->after('company_name');
            $table->string('billing_phone', 32)->nullable()->after('billing_email');
        });
    }

    public function down(): void
    {
        Schema::table('billing_details', function (Blueprint $table) {
            $table->dropColumn(['billing_email', 'billing_phone']);
        });
    }
};
