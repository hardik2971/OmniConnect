<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A quick reply may carry one file (image, video or document) sent with its text. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('canned_responses', function (Blueprint $table) {
            $table->foreignUuid('media_id')->nullable()->after('body')->constrained('media_uploads')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('canned_responses', function (Blueprint $table) {
            $table->dropConstrainedForeignId('media_id');
        });
    }
};
