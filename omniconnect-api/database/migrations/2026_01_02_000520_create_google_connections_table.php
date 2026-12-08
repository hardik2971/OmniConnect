<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** One Google (Sheets) OAuth connection per business. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('google_connections', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->unique()->constrained('businesses')->cascadeOnDelete();
            $table->string('google_email')->nullable();
            $table->text('access_token_encrypted')->nullable(); // encrypted cast
            $table->text('refresh_token_encrypted')->nullable(); // encrypted cast
            $table->timestamp('expiry_date')->nullable();
            $table->text('scope')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('google_connections');
    }
};
