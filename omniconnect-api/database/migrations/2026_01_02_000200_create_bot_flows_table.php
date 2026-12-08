<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Chatbot builder graph: flows, their uploaded media, nodes and edges, plus the
 * per-conversation runtime session that walks a flow.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bot_flows', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('name');
            $table->text('description')->nullable();
            // Inbound keyword triggers: a message matching one of these starts the flow.
            $table->json('trigger_keywords')->nullable();
            $table->string('trigger_match', 16)->default('exact'); // exact | contains
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->index(['business_id', 'name']);
        });

        Schema::create('bot_media', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('flow_id')->constrained('bot_flows')->cascadeOnDelete();
            $table->string('filename');
            $table->string('extension', 20);
            $table->unsignedBigInteger('filesize')->default(0);
            $table->string('sys_filename');
            $table->string('media_type', 16); // image | video | audio | document
            $table->timestamps();
        });

        Schema::create('bot_nodes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('flow_id')->constrained('bot_flows')->cascadeOnDelete();
            $table->string('node_type', 40);
            $table->string('label')->nullable();
            $table->float('position_x')->default(0);
            $table->float('position_y')->default(0);
            $table->boolean('is_start_node')->default(false);

            // Shared content
            $table->text('content_text')->nullable();
            $table->string('save_variable')->nullable();

            // Message node
            $table->uuid('bot_media_id')->nullable()->index();
            $table->json('buttons')->nullable();
            $table->json('media_items')->nullable();
            $table->boolean('media_with_caption')->nullable();

            // Question node
            $table->string('input_type', 16)->nullable();
            $table->string('choice_source', 20)->nullable();
            $table->json('choices')->nullable();
            $table->integer('days_ahead')->nullable();

            // Condition node
            $table->json('conditions')->nullable();

            // WhatsApp Flow node
            $table->text('header_text')->nullable();
            $table->text('footer_text')->nullable();
            $table->string('button_text')->nullable();
            $table->uuid('whatsapp_flow_id')->nullable();
            $table->boolean('fallback_enabled')->nullable();
            $table->text('fallback_message')->nullable();
            $table->integer('fallback_trigger_count')->nullable();

            // Google Sheet node
            $table->string('google_account')->nullable();
            $table->string('spreadsheet_id')->nullable();
            $table->string('spreadsheet_name')->nullable();
            $table->string('sheet_name')->nullable();
            $table->string('data_action', 50)->nullable();
            $table->json('row_values')->nullable();

            // Webhook node
            $table->string('webhook_url', 2048)->nullable();
            $table->string('webhook_method', 10)->nullable();
            $table->json('webhook_headers')->nullable();
            $table->text('webhook_body_template')->nullable();
            $table->string('webhook_body_type', 20)->nullable();
            $table->string('webhook_body_content_type', 100)->nullable();
            $table->json('webhook_body_params')->nullable();
            $table->json('webhook_query_params')->nullable();
            $table->json('webhook_expected_statuses')->nullable();
            $table->json('webhook_response_variables')->nullable();

            // Update Attribute / Set Tags
            $table->json('attribute_updates')->nullable();
            $table->json('tags')->nullable();

            // Assign Team / Assign User
            $table->string('assignment_type', 20)->nullable();
            $table->json('team_ids')->nullable();
            $table->boolean('direct_lead_to_owner')->nullable();
            $table->boolean('skip_offline_users')->nullable();
            $table->boolean('assign_outside_working_hours')->nullable();
            $table->string('assigned_user_id')->nullable(); // user id or "bot"

            // Trigger Chatbot / Update Chat Status / Template / Time Delay
            $table->uuid('trigger_flow_id')->nullable();
            $table->string('chat_status', 20)->nullable();
            $table->uuid('template_id')->nullable();
            $table->integer('delay_seconds')->nullable();

            // Catalog / Product
            $table->json('catalog_set_ids')->nullable();
            $table->json('product_ids')->nullable();

            // Notify Number
            $table->string('notify_country_code', 8)->nullable();
            $table->string('notify_phone', 32)->nullable();
            $table->string('notify_message_type', 20)->nullable();
            $table->uuid('notify_template_id')->nullable();
            $table->json('notify_template_variables')->nullable();
            $table->uuid('notify_material_id')->nullable();
            $table->uuid('notify_fallback_template_id')->nullable();
            $table->json('notify_fallback_template_variables')->nullable();

            // Collect Payment (Razorpay / Creem)
            $table->string('payment_kind', 20)->nullable();
            $table->string('payment_amount_mode', 20)->nullable();
            $table->decimal('payment_amount', 12, 2)->nullable();
            $table->string('payment_amount_variable')->nullable();
            $table->string('payment_description', 2048)->nullable();
            $table->integer('payment_expiry_minutes')->nullable();
            $table->string('payment_source', 20)->nullable();
            $table->uuid('payment_request_id')->nullable();

            $table->timestamps();
            $table->index(['flow_id', 'is_start_node']);
        });

        Schema::create('bot_edges', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('flow_id')->constrained('bot_flows')->cascadeOnDelete();
            $table->foreignUuid('source_node_id')->constrained('bot_nodes')->cascadeOnDelete();
            $table->foreignUuid('target_node_id')->constrained('bot_nodes')->cascadeOnDelete();
            $table->string('label')->nullable();
            $table->string('condition_value')->nullable();
            $table->integer('sort_order')->default(0);
            $table->timestamps();
            $table->index(['source_node_id', 'sort_order']);
        });

        Schema::create('conversation_bot_sessions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('conversation_id')->constrained('conversations')->cascadeOnDelete();
            $table->foreignUuid('flow_id')->constrained('bot_flows')->cascadeOnDelete();
            $table->uuid('current_node_id')->nullable();
            $table->json('variables')->nullable();
            // active | waiting | completed | handed_off | expired | error
            $table->string('status', 16)->default('active');
            $table->string('pending_flow_token')->nullable();
            $table->timestamp('resume_at')->nullable();
            $table->uuid('pending_payment_request_id')->nullable()->index('cbs_pending_payment');
            $table->uuid('pending_creem_payment_request_id')->nullable()->index('cbs_pending_creem_payment');
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('handed_off_at')->nullable();
            $table->timestamp('last_user_message_at')->nullable();
            $table->unsignedInteger('step_count')->default(0);
            $table->unsignedInteger('fallback_count')->default(0);
            $table->boolean('exit_notice_sent')->default(false);
            $table->timestamps();
            $table->unique('conversation_id');
            $table->index(['status', 'resume_at']);
            $table->index(['business_id', 'status']);
            $table->index('flow_id');
        });
    }

    public function down(): void
    {
        foreach (['conversation_bot_sessions', 'bot_edges', 'bot_nodes', 'bot_media', 'bot_flows'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
