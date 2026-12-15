<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Accounts a business signs in to: Meta, Google Calendar, Salesforce, Zoho. One per provider.
        Schema::create('connected_accounts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->string('provider', 32);
            $table->string('external_id', 191)->nullable();
            $table->string('name')->nullable();
            $table->text('access_token_encrypted');
            $table->text('refresh_token_encrypted')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->string('base_url', 500)->nullable(); // the account's own API address (Salesforce, Zoho)
            $table->json('settings')->nullable();
            $table->string('last_error', 1000)->nullable();
            $table->timestamp('last_synced_at')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['business_id', 'provider']);
        });

        Schema::create('channel_connections', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->string('type', 16); // telegram | sms | messenger | instagram
            $table->string('name', 100);
            $table->string('external_id', 64); // bot id, phone number, page id, Instagram account id
            $table->text('credentials')->nullable(); // encrypted; emptied on disconnect
            $table->json('details')->nullable();
            $table->string('status', 16)->default('connected'); // connected | disconnected
            $table->string('last_error', 1000)->nullable();
            $table->timestamp('last_inbound_at')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['business_id', 'type', 'external_id']);
            $table->index(['type', 'external_id']);
        });

        // Who a customer is on a channel. Kept after a disconnect, so the same people are recognised later.
        Schema::create('channel_identities', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('channel_connection_id')->constrained('channel_connections')->cascadeOnDelete();
            $table->foreignUuid('contact_id')->constrained('contacts')->cascadeOnDelete();
            $table->string('external_id', 64);
            $table->string('username', 100)->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();
            $table->unique(['channel_connection_id', 'external_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('channel_identities');
        Schema::dropIfExists('channel_connections');
        Schema::dropIfExists('connected_accounts');
    }
};
