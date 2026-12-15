<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Chatbot builder: what starts a flow, unpublished drafts of a live flow, and the settings of the new steps. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bot_flows', function (Blueprint $table) {
            // keyword | any_message | first_message | checkout_abandoned | manual
            $table->string('trigger_type', 30)->default('keyword')->after('description');
            $table->longText('draft_graph')->nullable();
            $table->timestamp('draft_updated_at')->nullable();
        });

        Schema::table('bot_nodes', function (Blueprint $table) {
            $table->unsignedInteger('wait_minutes')->nullable();
            $table->string('search_source', 20)->nullable(); // message | variable
            $table->string('search_variable')->nullable();
            $table->unsignedTinyInteger('search_limit')->nullable();
            $table->uuid('deal_pipeline_id')->nullable();
            $table->uuid('deal_stage_id')->nullable();
            $table->string('deal_title')->nullable();
            $table->string('deal_value')->nullable(); // a number or a {{variable}}
        });
    }

    public function down(): void
    {
        Schema::table('bot_flows', fn (Blueprint $table) => $table->dropColumn(['trigger_type', 'draft_graph', 'draft_updated_at']));
        Schema::table('bot_nodes', fn (Blueprint $table) => $table->dropColumn([
            'wait_minutes', 'search_source', 'search_variable', 'search_limit', 'deal_pipeline_id', 'deal_stage_id', 'deal_title', 'deal_value',
        ]));
    }
};
