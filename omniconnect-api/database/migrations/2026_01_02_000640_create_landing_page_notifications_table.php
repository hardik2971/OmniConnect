<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Marketing-website devices + web-push subscriptions (global, anonymous visitors). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('landing_page_notifications', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('visitor_id', 12)->nullable()->unique();
            $table->text('endpoint')->nullable();
            $table->string('endpoint_hash', 64)->nullable()->unique();
            $table->string('p256dh')->nullable();
            $table->string('auth')->nullable();
            $table->string('locale', 5)->default('en');
            $table->string('subscribed_page')->nullable();
            $table->boolean('is_active')->default(false);
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('last_sent_at')->nullable();
            $table->timestamps();
            $table->index(['is_active', 'locale']);
            $table->index(['is_active', 'last_seen_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('landing_page_notifications');
    }
};
