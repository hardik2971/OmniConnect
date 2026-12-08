<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Commerce catalog products (merchant-managed, mirrors the reference `products` model). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('products', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('name');
            $table->string('sku', 100)->nullable();
            $table->decimal('price', 10, 2)->nullable();
            $table->string('currency', 8)->nullable()->default('INR');
            $table->text('description')->nullable();
            $table->string('image_url', 2048)->nullable();
            $table->string('availability', 20)->default('in_stock'); // in_stock | out_of_stock
            $table->timestamps();
            $table->index(['business_id', 'created_at']);
            $table->index(['business_id', 'sku']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('products');
    }
};
