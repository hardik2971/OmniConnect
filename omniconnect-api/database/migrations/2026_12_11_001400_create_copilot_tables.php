<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The assistant's chats: private to the person who started them. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('copilot_threads', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('title', 120);
            $table->timestamp('last_message_at', 6)->nullable();
            $table->timestamps();
            $table->index(['business_id', 'user_id', 'last_message_at']);
        });

        Schema::create('copilot_messages', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('copilot_thread_id')->constrained('copilot_threads')->cascadeOnDelete();
            $table->unsignedInteger('position');
            $table->string('role', 16); // user | assistant
            $table->text('content');
            $table->json('data')->nullable(); // { links: [...], chatbot: {...} }
            $table->timestamps();
            $table->unique(['copilot_thread_id', 'position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('copilot_messages');
        Schema::dropIfExists('copilot_threads');
    }
};
