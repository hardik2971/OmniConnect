<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Invoice address / GSTIN of a business (one row per business). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('billing_details', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->unique()->constrained('businesses')->cascadeOnDelete();
            $table->string('company_name');
            $table->string('address_line1', 500);
            $table->string('address_line2', 500)->nullable();
            $table->string('address_line3', 500)->nullable();
            $table->string('city', 100);
            $table->string('zip', 20);
            $table->string('state', 100);
            $table->string('country', 100);
            $table->string('tax_id', 100)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('billing_details');
    }
};
