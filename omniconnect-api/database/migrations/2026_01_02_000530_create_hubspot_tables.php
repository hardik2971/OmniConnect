<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** HubSpot OAuth connection (one per business) + contact links for the two-way sync. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hubspot_connections', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->unique()->constrained('businesses')->cascadeOnDelete();
            $table->string('hub_id', 64)->nullable()->index();
            $table->string('hub_domain')->nullable();
            $table->string('account_email')->nullable();
            $table->text('access_token_encrypted')->nullable(); // encrypted cast
            $table->text('refresh_token_encrypted')->nullable(); // encrypted cast
            $table->timestamp('expiry_date')->nullable();
            $table->text('scope')->nullable();
            $table->timestamps();
        });

        Schema::create('hubspot_contact_links', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('contact_id')->constrained('contacts')->cascadeOnDelete();
            $table->string('hubspot_contact_id', 64);
            $table->string('last_synced_hash', 64)->nullable();
            $table->timestamp('last_synced_at')->nullable();
            $table->string('last_direction', 16)->nullable(); // import | export
            $table->timestamps();
            $table->unique(['business_id', 'contact_id']);
            $table->unique(['business_id', 'hubspot_contact_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hubspot_contact_links');
        Schema::dropIfExists('hubspot_connections');
    }
};
