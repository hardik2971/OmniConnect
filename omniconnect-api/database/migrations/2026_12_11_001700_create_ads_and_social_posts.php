<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Campaigns and figures are read from Meta when they are looked at; only the link to the account is kept.
        Schema::create('meta_ad_accounts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->string('external_id', 40); // act_123
            $table->string('name');
            $table->string('business_name')->nullable();
            $table->string('currency', 8);
            $table->string('timezone', 64)->nullable();
            $table->boolean('is_default')->default(false);
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['business_id', 'external_id']);
        });

        Schema::create('social_posts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->text('text')->nullable();
            $table->foreignUuid('media_id')->nullable()->constrained('media_uploads')->nullOnDelete();
            $table->json('targets'); // [{type: facebook|instagram, page_id, name, status, post_id, container_id, error}]
            $table->string('status', 16)->default('draft'); // draft | scheduled | publishing | published | partly | failed
            $table->timestamp('scheduled_at')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['status', 'scheduled_at']);
            $table->index(['business_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('social_posts');
        Schema::dropIfExists('meta_ad_accounts');
    }
};
