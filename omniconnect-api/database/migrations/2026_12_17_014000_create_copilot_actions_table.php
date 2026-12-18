<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Changes the assistant suggests. Nothing runs until the person presses Confirm; the rows stay as the record of
 * who did what, even when the chat they came from is deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('copilot_actions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('copilot_thread_id')->nullable()->constrained('copilot_threads')->nullOnDelete();
            $table->foreignUuid('copilot_message_id')->nullable()->constrained('copilot_messages')->nullOnDelete();
            $table->foreignUuid('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('user_name')->nullable(); // kept for the record if the person is removed
            $table->string('type', 40);
            $table->json('params');
            $table->string('title', 255);
            $table->json('details')->nullable(); // lines under the title: names of the chats, contacts…
            $table->string('warning', 500)->nullable();
            $table->string('status', 12)->default('proposed'); // proposed | running | confirmed | cancelled | failed | expired
            $table->string('result', 500)->nullable();
            $table->string('error', 500)->nullable();
            $table->timestamp('expires_at');
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
            $table->index(['business_id', 'user_id', 'status']);
            $table->index(['business_id', 'type', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('copilot_actions');
    }
};
