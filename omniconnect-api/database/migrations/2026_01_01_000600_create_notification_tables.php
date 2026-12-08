<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** In-app notifications, per-user notification preferences and Web Push subscriptions. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notifications', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('user_id')->nullable()->constrained('users')->cascadeOnDelete(); // null = every member
            $table->uuid('conversation_id')->nullable()->index();
            $table->uuid('message_id')->nullable()->index();
            $table->string('type', 32)->default('system'); // conversation | appointment | campaign | payment | system | …
            $table->string('event', 48)->nullable(); // msg_received | chat_initiated | assigned_agent | assigned_team | assigned_message
            $table->string('title');
            $table->string('body', 512)->nullable();
            $table->string('link', 512)->nullable();
            $table->json('data')->nullable();
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
            $table->index(['business_id', 'user_id', 'read_at']);
        });

        Schema::create('notification_preferences', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            foreach (['allow_desktop', 'allow_sound', 'msg_received_desktop', 'msg_received_sound',
                'chat_initiated_desktop', 'chat_initiated_sound', 'assigned_agent_desktop', 'assigned_agent_sound',
                'assigned_team_desktop', 'assigned_team_sound', 'assigned_message_desktop', 'assigned_message_sound',
                'call_sound', 'available_to_take_calls', 'in_app_enabled'] as $flag) {
                $table->boolean($flag)->default(true);
            }
            $table->json('muted_types')->nullable(); // notification types the user does not want in-app
            $table->string('notification_sound', 16)->default('default');
            $table->timestamps();
            $table->unique(['business_id', 'user_id']);
        });

        Schema::create('push_subscriptions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('device_id', 191);
            $table->string('provider', 16)->default('webpush'); // webpush | fcm | apns
            $table->string('platform', 16)->nullable(); // web | android | ios
            $table->text('token')->nullable();
            $table->text('endpoint')->nullable();
            $table->string('endpoint_hash', 64)->nullable()->index();
            $table->string('p256dh')->nullable();
            $table->string('auth')->nullable();
            $table->string('user_agent', 512)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'business_id', 'device_id']);
            $table->index(['business_id', 'is_active']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('push_subscriptions');
        Schema::dropIfExists('notification_preferences');
        Schema::dropIfExists('notifications');
    }
};
