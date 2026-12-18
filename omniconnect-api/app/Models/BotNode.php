<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One step of a bot flow. Which columns matter depends on `node_type` (see BotNode::TYPES). */
class BotNode extends TenantModel
{
    public const TYPES = [
        'message', 'question', 'condition', 'whatsapp_flow', 'google_sheet', 'webhook', 'subscribe', 'unsubscribe',
        'update_attribute', 'set_tags', 'assign_team', 'assign_user', 'trigger_chatbot', 'update_chat_status',
        'template', 'time_delay', 'catalog', 'product', 'start-ai-agent', 'notify_number', 'collect_payment',
        'collect_payment_creem', 'wait_reply', 'end_session', 'search_product', 'create_deal',
        ...self::VOICE_TYPES,
    ];

    /** Steps of a voice flow (offered only there). */
    public const VOICE_TYPES = [
        'voice_say', 'voice_play', 'voice_menu', 'voice_digits', 'voice_speech', 'voice_bot', 'voice_transfer',
        'voice_hours', 'voice_record', 'voice_hangup',
    ];

    /** Chat steps that also work on a phone call. */
    public const VOICE_SHARED_TYPES = ['condition', 'update_attribute'];

    /** Every column the builder may write (also the shape returned to the builder). */
    public const ATTRIBUTES = [
        'node_type', 'label', 'position_x', 'position_y', 'is_start_node',
        'content_text', 'save_variable', 'bot_media_id', 'buttons', 'media_items', 'media_with_caption', 'input_type',
        'choice_source', 'choices', 'days_ahead', 'conditions',
        'header_text', 'footer_text', 'button_text', 'whatsapp_flow_id',
        'fallback_enabled', 'fallback_message', 'fallback_trigger_count',
        'google_account', 'spreadsheet_id', 'spreadsheet_name', 'sheet_name', 'data_action', 'row_values',
        'webhook_url', 'webhook_method', 'webhook_headers', 'webhook_body_template', 'webhook_body_type',
        'webhook_body_content_type', 'webhook_body_params', 'webhook_query_params', 'webhook_expected_statuses',
        'webhook_response_variables',
        'attribute_updates', 'tags',
        'assignment_type', 'team_ids', 'direct_lead_to_owner', 'skip_offline_users', 'assign_outside_working_hours',
        'assigned_user_id', 'trigger_flow_id', 'chat_status', 'template_id', 'delay_seconds',
        'catalog_set_ids', 'product_ids',
        'notify_country_code', 'notify_phone', 'notify_message_type', 'notify_template_id',
        'notify_template_variables', 'notify_material_id', 'notify_fallback_template_id',
        'notify_fallback_template_variables',
        'payment_kind', 'payment_amount_mode', 'payment_amount', 'payment_amount_variable',
        'payment_description', 'payment_expiry_minutes', 'payment_source', 'payment_request_id', 'ai_chatbot_id',
        'wait_minutes', 'search_source', 'search_variable', 'search_limit',
        'deal_pipeline_id', 'deal_stage_id', 'deal_title', 'deal_value', 'voice_settings',
    ];

    protected function casts(): array
    {
        return [
            'position_x' => 'float',
            'position_y' => 'float',
            'is_start_node' => 'boolean',
            'buttons' => 'array',
            'media_items' => 'array',
            'media_with_caption' => 'boolean',
            'choices' => 'array',
            'days_ahead' => 'integer',
            'conditions' => 'array',
            'fallback_enabled' => 'boolean',
            'fallback_trigger_count' => 'integer',
            'row_values' => 'array',
            'webhook_headers' => 'array',
            'webhook_body_params' => 'array',
            'webhook_query_params' => 'array',
            'webhook_expected_statuses' => 'array',
            'webhook_response_variables' => 'array',
            'attribute_updates' => 'array',
            'tags' => 'array',
            'team_ids' => 'array',
            'direct_lead_to_owner' => 'boolean',
            'skip_offline_users' => 'boolean',
            'assign_outside_working_hours' => 'boolean',
            'delay_seconds' => 'integer',
            'catalog_set_ids' => 'array',
            'product_ids' => 'array',
            'notify_template_variables' => 'array',
            'notify_fallback_template_variables' => 'array',
            'payment_amount' => 'float',
            'payment_expiry_minutes' => 'integer',
            'wait_minutes' => 'integer',
            'search_limit' => 'integer',
            'voice_settings' => 'array',
        ];
    }

    public function flow(): BelongsTo
    {
        return $this->belongsTo(BotFlow::class, 'flow_id');
    }

    public function media(): BelongsTo
    {
        return $this->belongsTo(BotMedia::class, 'bot_media_id');
    }

    public function outgoingEdges(): HasMany
    {
        return $this->hasMany(BotEdge::class, 'source_node_id')->orderBy('sort_order');
    }
}
