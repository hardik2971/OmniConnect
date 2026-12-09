<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Knowledge base entries can be switched off without deleting them; the AI agent reads only active ones. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('knowledge_base_entries', 'is_active')) {
            Schema::table('knowledge_base_entries', function (Blueprint $table) {
                $table->boolean('is_active')->default(true)->after('content');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('knowledge_base_entries', 'is_active')) {
            Schema::table('knowledge_base_entries', function (Blueprint $table) {
                $table->dropColumn('is_active');
            });
        }
    }
};
