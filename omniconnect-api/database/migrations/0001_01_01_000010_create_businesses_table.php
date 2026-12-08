<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A business = one tenant = one WhatsApp Business Account connection
 * (reference: whatsapp_business_accounts). Every tenant table carries business_id.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('businesses', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('business_code', 8)->unique(); // public "Business ID" shown in UI and mails
            $table->string('name');
            $table->string('gstin', 15)->nullable();
            $table->string('phone', 20)->nullable();
            $table->string('email')->nullable();
            $table->string('logo_url', 512)->nullable();
            $table->string('address_line1')->nullable();
            $table->string('address_line2')->nullable();
            $table->string('city', 100)->nullable();
            $table->string('state', 100)->nullable();
            $table->string('country', 100)->nullable();
            $table->string('pincode', 10)->nullable();
            $table->string('about', 139)->nullable();
            $table->string('description', 512)->nullable();
            $table->string('industry', 64)->nullable();
            $table->json('websites')->nullable();
            $table->boolean('is_active')->default(true);

            // WhatsApp Cloud API channel
            $table->string('phone_number_id')->nullable()->index();
            $table->string('waba_id')->nullable()->index();
            $table->string('phone_number', 20)->nullable();
            $table->string('display_name')->nullable();
            $table->string('quality_rating', 16)->nullable();
            $table->string('messaging_limit_tier', 32)->nullable();
            $table->text('access_token')->nullable(); // encrypted cast
            $table->string('channel_status', 24)->default('not_connected'); // not_connected|pending|connected|disconnected|restricted
            $table->timestamp('connected_at')->nullable();
            $table->timestamp('disconnected_at')->nullable();
            $table->boolean('is_coexistence')->default(false);
            $table->string('catalog_id')->nullable();
            $table->string('catalog_name')->nullable();
            $table->timestamp('catalog_connected_at')->nullable();
            $table->boolean('calling_enabled')->default(false);
            $table->string('calling_language', 10)->nullable();
            $table->uuid('call_auto_assign_user_id')->nullable();
            $table->timestamp('profile_synced_at')->nullable();

            // Account / security / preferences
            $table->uuid('owner_user_id')->nullable()->index();
            $table->timestamp('trial_ends_at')->nullable();
            $table->boolean('two_factor_enabled')->default(false);
            $table->string('two_factor_method', 16)->nullable(); // email|totp
            $table->text('two_factor_secret')->nullable(); // encrypted cast
            $table->timestamp('tokens_invalidated_at')->nullable();
            $table->string('timezone', 64)->default('Asia/Kolkata');
            $table->string('language', 10)->default('en');
            $table->string('content_direction', 3)->default('ltr');
            $table->boolean('phone_masking_enabled')->default(false);
            $table->boolean('phone_masking_except_team_inbox')->default(false);
            $table->timestamps();
            $table->softDeletes();
            $table->uuid('deleted_by_user_id')->nullable();
        });

        Schema::create('business_user', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->json('roles');
            $table->boolean('is_active')->default(true);
            $table->uuid('invited_by')->nullable();
            $table->string('invitation_token', 64)->nullable()->unique();
            $table->timestamp('invitation_expires_at')->nullable();
            $table->timestamp('accepted_at')->nullable();
            $table->timestamps();
            $table->unique(['business_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('business_user');
        Schema::dropIfExists('businesses');
    }
};
