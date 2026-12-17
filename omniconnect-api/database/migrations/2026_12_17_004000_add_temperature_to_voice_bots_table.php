<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('voice_bots', function (Blueprint $table) {
            // How much the wording of the answers varies (0 = always the same, 1 = most varied).
            $table->decimal('temperature', 3, 2)->default(0.4)->after('instructions');
        });
    }

    public function down(): void
    {
        Schema::table('voice_bots', function (Blueprint $table) {
            $table->dropColumn('temperature');
        });
    }
};
