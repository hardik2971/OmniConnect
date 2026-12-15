<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Visual form builder: an internal note on the form, and a line under each screen's title. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_flows', fn (Blueprint $table) => $table->string('description', 500)->nullable()->after('name'));
        Schema::table('whatsapp_flow_screens', fn (Blueprint $table) => $table->string('subtitle')->nullable()->after('title'));
    }

    public function down(): void
    {
        Schema::table('whatsapp_flows', fn (Blueprint $table) => $table->dropColumn('description'));
        Schema::table('whatsapp_flow_screens', fn (Blueprint $table) => $table->dropColumn('subtitle'));
    }
};
