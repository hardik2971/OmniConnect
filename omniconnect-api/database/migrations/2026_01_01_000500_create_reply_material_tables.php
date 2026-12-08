<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Quick replies and the reusable "materials" used by the inbox and automations. */
return new class extends Migration
{
    public function up(): void
    {
        $base = function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
        };

        Schema::create('canned_responses', function (Blueprint $table) use ($base) {
            $base($table);
            $table->string('title', 100);
            $table->string('shortcut', 50)->nullable();
            $table->text('body');
            $table->timestamps();
            $table->unique(['business_id', 'title']);
        });

        Schema::create('text_materials', function (Blueprint $table) use ($base) {
            $base($table);
            $table->string('title');
            $table->text('content');
            $table->timestamps();
            $table->unique(['business_id', 'title']);
        });

        Schema::create('media_materials', function (Blueprint $table) use ($base) {
            $base($table);
            $table->string('type', 16); // image | video | sticker | document
            $table->string('title');
            $table->string('url', 1024);
            $table->foreignUuid('media_upload_id')->nullable()->constrained('media_uploads')->nullOnDelete();
            $table->timestamps();
            $table->unique(['business_id', 'type', 'title']);
        });

        Schema::create('contact_attribute_materials', function (Blueprint $table) use ($base) {
            $base($table);
            $table->string('name');
            $table->json('attributes'); // [{ attribute, value }]
            $table->timestamps();
            $table->unique(['business_id', 'name']);
        });

        Schema::create('user_assignment_materials', function (Blueprint $table) use ($base) {
            $base($table);
            $table->string('name');
            $table->text('description')->nullable();
            $table->foreignUuid('assigned_to')->constrained('users')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['business_id', 'name']);
        });

        Schema::create('team_assignment_materials', function (Blueprint $table) use ($base) {
            $base($table);
            $table->string('name');
            $table->text('description')->nullable();
            $table->foreignUuid('assigned_to')->constrained('teams')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['business_id', 'name']);
        });

        Schema::create('notification_materials', function (Blueprint $table) use ($base) {
            $base($table);
            $table->string('title');
            $table->json('user_ids');
            $table->timestamps();
            $table->unique(['business_id', 'title']);
        });
    }

    public function down(): void
    {
        foreach (['notification_materials', 'team_assignment_materials', 'user_assignment_materials',
            'contact_attribute_materials', 'media_materials', 'text_materials', 'canned_responses'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
