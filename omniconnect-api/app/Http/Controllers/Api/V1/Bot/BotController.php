<?php

namespace App\Http\Controllers\Api\V1\Bot;

use App\Http\Controllers\Controller;
use App\Models\BotFlow;
use App\Models\BotNode;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\PhoneLine;
use App\Services\Bot\BotFlowSimulator;
use App\Services\Bot\BotService;
use App\Services\Bot\ChatbotSettingsService;
use App\Services\Bot\WebhookNodeService;
use App\Services\Bot\WebhookRequestBuilder;
use App\Services\Bot\WebhookRequestException;
use App\Services\Phone\VoiceFlow;
use App\Services\Phone\Voices;
use App\Support\ApiResponse;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Chatbot builder: flows (+ whole-graph save/import/duplicate), media, triggers, webhook test, settings. */
class BotController extends Controller
{
    private const MEDIA_EXTENSIONS = [
        'image' => ['jpg', 'jpeg', 'png', 'webp', 'gif'],
        'video' => ['mp4', '3gp'],
        'document' => ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'txt', 'csv'],
        // Played on phone calls by voice flows (formats Twilio can play).
        'audio' => ['mp3', 'wav'],
    ];

    public function __construct(private BotService $bots) {}

    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'page' => 'nullable|integer|min:1', 'per_page' => 'nullable|integer|min:1', 'perPage' => 'nullable|integer|min:1',
            'search' => 'nullable|string|max:255', 'is_active' => 'sometimes|in:true,false,0,1',
            'trigger_type' => ['nullable', Rule::in(BotFlow::TRIGGERS)],
        ]);
        $perPage = min(max((int) ($request->query('per_page') ?? $request->query('perPage') ?? 20), 1), 100);

        return ApiResponse::paginated($this->bots->paginate($request->only(['search', 'sort', 'order', 'is_active', 'trigger_type']), $perPage), 'Bot flows retrieved successfully');
    }

    public function show(string $flowId): JsonResponse
    {
        $flow = $this->bots->find($flowId);

        return $flow ? ApiResponse::success($flow, 'Bot flow retrieved successfully') : ApiResponse::error('Bot flow not found', 404);
    }

    public function runs(Request $request, string $flowId): JsonResponse
    {
        $q = $request->validate([
            'status' => 'nullable|in:running,completed,handed_off,expired,error,replaced',
            'page' => 'nullable|integer|min:1', 'per_page' => 'nullable|integer|min:1|max:100',
        ]);
        BotFlow::findOrFail($flowId);

        return ApiResponse::paginated($this->bots->runs($flowId, $q, (int) ($q['per_page'] ?? 20)), 'Chatbot runs retrieved');
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate($this->flowRules(true));
        if ($limited = $this->chatbotLimit()) {
            return $limited;
        }
        if ($this->bots->nameExists($data['name'])) {
            return ApiResponse::error('A chatbot with this name already exists.', 400);
        }

        return ApiResponse::created($this->bots->transform($this->bots->create($data, $request->user()?->id)), 'Bot flow created successfully');
    }

    public function update(Request $request, string $flowId): JsonResponse
    {
        $flow = BotFlow::find($flowId);
        if (! $flow) {
            return ApiResponse::error('Bot flow not found', 404);
        }
        $data = $request->validate($this->flowRules(false));
        if (isset($data['trigger_type']) && ($data['trigger_type'] === BotFlow::PHONE_CALL) !== $flow->isVoice()) {
            return ApiResponse::error($flow->isVoice() ? 'A voice flow stays a voice flow. Create a chatbot for chats.' : 'A chatbot can\'t become a voice flow. Create a voice flow instead.', 422);
        }
        if (isset($data['name']) && $this->bots->nameExists($data['name'], $flow->id)) {
            return ApiResponse::error('A chatbot with this name already exists.', 400);
        }
        // Going live needs a runnable flow (an already-live flow can still be edited or turned off), and so does
        // a live flow that gets another start trigger.
        $goesLive = ($data['is_active'] ?? false) && ! $flow->is_active;
        $newTrigger = $flow->is_active && ($data['is_active'] ?? true) && isset($data['trigger_type']) && $data['trigger_type'] !== $flow->trigger_type;
        if ($goesLive || $newTrigger) {
            $problems = $this->bots->liveProblems((clone $flow)->fill(['trigger_type' => $data['trigger_type'] ?? $flow->trigger_type]));
            if ($problems) {
                return $this->notReady($problems);
            }
        }

        return ApiResponse::success($this->bots->transform($this->bots->update($flow, $data)), 'Bot flow updated successfully');
    }

    public function destroy(string $flowId): JsonResponse
    {
        $flow = BotFlow::find($flowId);
        if (! $flow) {
            return ApiResponse::error('Bot flow not found', 404);
        }
        $this->bots->delete($flow);

        return ApiResponse::success(null, 'Bot flow deleted successfully');
    }

    public function duplicate(Request $request, string $flowId): JsonResponse
    {
        $flow = BotFlow::find($flowId);
        if (! $flow) {
            return ApiResponse::error('Bot flow not found', 404);
        }
        if ($limited = $this->chatbotLimit()) {
            return $limited;
        }

        return ApiResponse::created($this->bots->duplicate($flow, $request->user()?->id), 'Bot flow duplicated successfully');
    }

    public function save(Request $request, string $flowId): JsonResponse
    {
        $flow = BotFlow::find($flowId);
        if (! $flow) {
            return ApiResponse::error('Bot flow not found', 404);
        }
        $request->validate($this->graphRules());
        // validated() drops nested keys without their own rule; the service whitelists node columns itself.
        $data = $request->only(['nodes', 'edges']);
        if ($blocked = $this->blockedNodeTypes($data['nodes']) ?? $this->misplacedSteps($flow, $data['nodes'])) {
            return $blocked;
        }

        try {
            return ApiResponse::success($this->bots->saveGraph($flow, $data['nodes'], $data['edges']), 'Bot flow saved successfully');
        } catch (\InvalidArgumentException $e) {
            return ApiResponse::error($e->getMessage(), 422);
        }
    }

    /** Unpublished changes of a live chatbot; customers keep the published version. */
    public function saveDraft(Request $request, string $flowId): JsonResponse
    {
        $flow = BotFlow::findOrFail($flowId);
        $request->validate($this->graphRules());

        return $this->blockedNodeTypes($request->input('nodes', []))
            ?? $this->misplacedSteps($flow, $request->input('nodes', []))
            ?? ApiResponse::success($this->bots->saveDraft($flow, $request->input('nodes', []), $request->input('edges', [])), 'Draft saved');
    }

    public function discardDraft(string $flowId): JsonResponse
    {
        return ApiResponse::success($this->bots->discardDraft(BotFlow::findOrFail($flowId)), 'Draft discarded');
    }

    /** Puts the posted graph in front of customers, if it can run. */
    public function publish(Request $request, string $flowId): JsonResponse
    {
        $flow = BotFlow::findOrFail($flowId);
        $request->validate($this->graphRules());
        $nodes = $request->input('nodes', []);
        if ($blocked = $this->blockedNodeTypes($nodes) ?? $this->misplacedSteps($flow, $nodes)) {
            return $blocked;
        }
        $edges = collect($request->input('edges', []))->map(fn ($e) => ['source_node_id' => (string) ($e['source_node_id'] ?? ''), 'condition_value' => $e['condition_value'] ?? null]);
        if ($problems = $this->bots->graphProblems($flow, BotService::unsavedNodes($nodes), $edges)) {
            return $this->notReady($problems);
        }
        try {
            $this->bots->saveGraph($flow, $nodes, $request->input('edges', []));
        } catch (\InvalidArgumentException $e) {
            return ApiResponse::error($e->getMessage(), 422);
        }
        $this->bots->update($flow, ['is_active' => true]);

        return ApiResponse::success($this->bots->find($flow->id), 'Chatbot published');
    }

    /** Dry run of the posted graph: sends nothing and changes nothing. */
    public function simulate(Request $request, string $flowId, BotFlowSimulator $simulator): JsonResponse
    {
        BotFlow::findOrFail($flowId);
        $data = $request->validate($this->graphRules() + [
            'contact_id' => ['nullable', 'uuid', Rule::exists('contacts', 'id')->where('business_id', Tenant::id())],
            'message' => 'nullable|string|max:1000',
            'outcome' => 'nullable|string|max:40',
            'state' => 'nullable|array',
            'state.node_id' => 'required_with:state|string|max:255',
            'state.variables' => 'nullable|array|max:200',
            'state.attributes' => 'nullable|array|max:500',
            'state.tags' => 'nullable|array|max:500',
            'state.last_message' => 'nullable|string|max:1000',
        ]);
        $contact = isset($data['contact_id']) ? Contact::find($data['contact_id']) : null;

        return ApiResponse::success($simulator->run($request->input('nodes', []), $request->input('edges', []), $contact,
            $data['message'] ?? null, $data['outcome'] ?? null, $request->input('state')), 'Dry run finished');
    }

    public function import(Request $request): JsonResponse
    {
        $data = $request->validate($this->flowRules(true) + $this->graphRules());
        $data['nodes'] = $request->input('nodes', []);
        $data['edges'] = $request->input('edges', []);
        if ($limited = $this->chatbotLimit()) {
            return $limited;
        }
        if ($blocked = $this->blockedNodeTypes($data['nodes']) ?? $this->misplacedSteps(new BotFlow(['trigger_type' => $data['trigger_type'] ?? 'keyword']), $data['nodes'])) {
            return $blocked;
        }
        if ($this->bots->nameExists($data['name'])) {
            return ApiResponse::error('A chatbot with this name already exists.', 409, [
                'data' => ['code' => 'CHATBOT_NAME_TAKEN', 'suggested_name' => $this->bots->suggestName($data['name'])],
            ]);
        }

        try {
            return ApiResponse::created($this->bots->import($data, $request->user()?->id), 'Chatbot imported successfully');
        } catch (\InvalidArgumentException $e) {
            return ApiResponse::error($e->getMessage(), 422);
        }
    }

    public function uploadMedia(Request $request, string $flowId): JsonResponse
    {
        $flow = BotFlow::find($flowId);
        if (! $flow) {
            return ApiResponse::error('Bot flow not found.', 404);
        }
        $request->validate(['file' => 'required|file|max:15360']);
        $file = $request->file('file');
        $mime = strtolower((string) $file->getMimeType());
        $type = match (true) {
            str_starts_with($mime, 'image/') => 'image',
            str_starts_with($mime, 'video/') => 'video',
            str_starts_with($mime, 'audio/') => 'audio',
            default => 'document',
        };
        $ext = strtolower($file->getClientOriginalExtension());
        if (! in_array($ext, self::MEDIA_EXTENSIONS[$type], true)) {
            return ApiResponse::error('Invalid file type. Allowed: '.strtoupper(implode(', ', self::MEDIA_EXTENSIONS[$type])), 400);
        }

        return ApiResponse::created($this->bots->uploadMedia($flow, $file, $type), 'Media uploaded successfully');
    }

    public function triggerConversation(Request $request, string $flowId): JsonResponse
    {
        $data = $request->validate(['conversation_id' => 'required|uuid']);
        $flow = BotFlow::find($flowId);
        if (! $flow) {
            return ApiResponse::error('Bot flow not found', 404);
        }
        $conversation = Conversation::accessibleBy($request->user())->find($data['conversation_id']);
        if (! $conversation) {
            return ApiResponse::error('Conversation not found', 404);
        }

        try {
            return ApiResponse::success($this->bots->triggerForConversation($flow, $conversation), 'Bot flow triggered successfully');
        } catch (\DomainException $e) {
            return ApiResponse::error($e->getMessage(), 400);
        }
    }

    /** PUT /bot/flows/{id}/phone-lines — the phone lines a voice flow answers (administrators). */
    public function phoneLines(Request $request, string $flowId): JsonResponse
    {
        $flow = BotFlow::findOrFail($flowId);
        $data = $request->validate([
            'phone_line_ids' => 'present|array|max:100',
            'phone_line_ids.*' => ['uuid', Rule::exists('phone_lines', 'id')->where('business_id', Tenant::idOrFail())->where('status', PhoneLine::CONNECTED),
                // Exotel can't run voice flows.
                Rule::exists('phone_lines', 'id')->where('provider', PhoneLine::TWILIO)],
        ], ['phone_line_ids.*.exists' => 'Choose connected Twilio numbers. '.PhoneLine::EXOTEL_ONLY_CALLS]);

        try {
            return ApiResponse::success($this->bots->linkPhoneLines($flow, array_values(array_unique($data['phone_line_ids']))), 'Phone numbers saved');
        } catch (\DomainException $e) {
            return ApiResponse::error($e->getMessage(), 422);
        }
    }

    public function testWebhook(Request $request, WebhookNodeService $service): JsonResponse
    {
        $kv = fn (string $field) => [
            $field => 'sometimes|array|max:100', "{$field}.*.key" => 'required|string', "{$field}.*.value" => 'present|nullable|string',
        ];
        $request->validate([
            'url' => 'required|string|max:2048',
            'method' => ['sometimes', Rule::in(WebhookRequestBuilder::METHODS)],
            'body_type' => ['sometimes', Rule::in(WebhookRequestBuilder::BODY_TYPES)],
            'body_template' => 'nullable|string',
            'body_content_type' => 'nullable|string|max:100',
            'variables' => 'sometimes|array',
            'response_variables' => 'sometimes|array',
            'response_variables.*.variableName' => 'required|string',
            'response_variables.*.responsePath' => 'nullable|string',
            'response_variables.*.targetType' => 'nullable|in:custom_attribute,variable',
            'response_variables.*.kind' => 'nullable|in:value,list',
        ] + $kv('headers') + $kv('query_params') + $kv('body_params'));
        $data = $request->only(['url', 'method', 'headers', 'query_params', 'body_type', 'body_template', 'body_content_type', 'body_params', 'variables', 'response_variables']);

        try {
            // An upstream 4xx/5xx is still a successful test: the operator needs to see it.
            return ApiResponse::success($service->test($data), 'Webhook request completed');
        } catch (WebhookRequestException $e) {
            return ApiResponse::error($e->getMessage(), 400);
        } catch (\Throwable $e) {
            return ApiResponse::error('Webhook request failed: '.$e->getMessage(), 400);
        }
    }

    public function settings(ChatbotSettingsService $settings): JsonResponse
    {
        return ApiResponse::success($settings->get(), 'Chatbot settings retrieved successfully');
    }

    public function updateSettings(Request $request, ChatbotSettingsService $settings): JsonResponse
    {
        $data = $request->validate([
            'fallback_enabled' => 'sometimes|boolean',
            'fallback_message' => 'sometimes|nullable|string|max:1024',
            'fallback_max_triggers' => 'sometimes|integer|min:1|max:10',
            'timer_minutes' => 'sometimes|integer|min:0|max:1440',
            'exit_notification_enabled' => 'sometimes|boolean',
            'exit_notification_message' => 'sometimes|nullable|string|max:1024',
            'exit_notification_minutes_before' => 'sometimes|integer|min:0|max:60',
            'default_flow_id' => ['sometimes', 'nullable', 'uuid', Rule::exists('bot_flows', 'id')->where('business_id', Tenant::id())],
        ]);

        return ApiResponse::success($settings->upsert($data), 'Chatbot settings updated successfully');
    }

    // ---- helpers -------------------------------------------------------------------------

    private function notReady(array $problems): JsonResponse
    {
        return ApiResponse::error('This chatbot can\'t go live yet. '.implode(' ', $problems), 422, [
            'data' => ['code' => 'CHATBOT_NOT_READY', 'problems' => $problems],
        ]);
    }

    private function flowRules(bool $creating): array
    {
        return [
            'trigger_type' => ['sometimes', Rule::in(BotFlow::TRIGGERS)],
            'name' => ($creating ? 'required' : 'sometimes').'|string|min:1|max:255',
            'description' => 'sometimes|nullable|string|max:5000',
            'trigger_keywords' => 'sometimes|nullable|array|max:50',
            'trigger_keywords.*' => 'string|max:100',
            'trigger_match' => 'sometimes|in:exact,contains',
            'voice' => ['sometimes', 'nullable', Rule::in(array_keys(Voices::ALL))],
            'is_active' => 'sometimes|boolean',
        ];
    }

    private function graphRules(): array
    {
        $kv = fn (string $f) => [$f => 'nullable|array', "{$f}.*.key" => 'required|string', "{$f}.*.value" => 'present|nullable|string'];

        return [
            'nodes' => 'present|array|max:500',
            'nodes.*.client_id' => 'required|string|max:255',
            'nodes.*.node_type' => ['required', Rule::in(BotNode::TYPES)],
            'nodes.*.label' => 'nullable|string|max:255',
            'nodes.*.position_x' => 'nullable|numeric',
            'nodes.*.position_y' => 'nullable|numeric',
            'nodes.*.is_start_node' => 'nullable|boolean',
            'nodes.*.content_text' => 'nullable|string',
            'nodes.*.save_variable' => 'nullable|string|max:255',
            'nodes.*.bot_media_id' => 'nullable|string',
            'nodes.*.buttons' => 'nullable|array|max:10',
            'nodes.*.buttons.*' => 'nullable|string',
            'nodes.*.media_items' => 'nullable|array',
            'nodes.*.media_items.*.media_type' => 'nullable|in:image,video,audio,document',
            'nodes.*.media_items.*.pending_media_filename' => 'nullable|string|max:500',
            'nodes.*.media_with_caption' => 'nullable|boolean',
            'nodes.*.pending_media_data' => 'nullable|string',
            'nodes.*.pending_media_filename' => 'nullable|string|max:500',
            'nodes.*.input_type' => 'nullable|in:text,number,phone,email,date,choice',
            'nodes.*.choice_source' => 'nullable|in:manual,service,date,time_slot,webhook_list',
            'nodes.*.choices' => 'nullable|array',
            'nodes.*.choices.*' => 'nullable|string',
            'nodes.*.days_ahead' => 'nullable|integer|min:1|max:30',
            'nodes.*.conditions' => 'nullable|array',
            'nodes.*.conditions.*.source' => 'nullable|in:variable,tag',
            'nodes.*.wait_minutes' => 'nullable|integer|min:1|max:1440',
            'nodes.*.search_source' => 'nullable|in:message,variable',
            'nodes.*.search_variable' => 'nullable|string|max:255',
            'nodes.*.search_limit' => 'nullable|integer|min:1|max:10',
            'nodes.*.deal_pipeline_id' => 'nullable|uuid',
            'nodes.*.deal_stage_id' => 'nullable|uuid',
            'nodes.*.deal_title' => 'nullable|string|max:255',
            'nodes.*.deal_value' => 'nullable|string|max:255',
            'nodes.*.ai_chatbot_id' => 'nullable|uuid',
            'nodes.*.header_text' => 'nullable|string|max:60',
            'nodes.*.footer_text' => 'nullable|string|max:60',
            'nodes.*.button_text' => 'nullable|string|max:255',
            'nodes.*.whatsapp_flow_id' => 'nullable|uuid',
            'nodes.*.fallback_enabled' => 'nullable|boolean',
            'nodes.*.fallback_message' => 'nullable|string',
            'nodes.*.fallback_trigger_count' => 'nullable|integer',
            'nodes.*.row_values' => 'nullable|array',
            'nodes.*.row_values.*.name' => 'required|string',
            'nodes.*.row_values.*.value' => 'present|nullable|string',
            'nodes.*.webhook_url' => 'nullable|string|max:2048',
            'nodes.*.webhook_method' => 'nullable|string|max:10',
            'nodes.*.webhook_body_template' => 'nullable|string',
            'nodes.*.webhook_body_type' => ['nullable', Rule::in(WebhookRequestBuilder::BODY_TYPES)],
            'nodes.*.webhook_body_content_type' => 'nullable|string|max:100',
            'nodes.*.webhook_expected_statuses' => 'nullable|array|max:20',
            'nodes.*.webhook_expected_statuses.*' => 'regex:/^[1-5][0-9]{2}$/',
            'nodes.*.webhook_response_variables' => 'nullable|array',
            'nodes.*.webhook_response_variables.*.variableName' => 'required|string',
            'nodes.*.attribute_updates' => 'nullable|array',
            'nodes.*.attribute_updates.*.type' => 'nullable|in:custom_attribute,variable',
            'nodes.*.attribute_updates.*.attribute' => 'required|string',
            'nodes.*.attribute_updates.*.value' => 'present|nullable|string',
            'nodes.*.tags' => 'nullable|array',
            'nodes.*.tags.*' => 'string|max:100',
            'nodes.*.assignment_type' => 'nullable|in:direct,round_robin',
            'nodes.*.team_ids' => 'nullable|array',
            'nodes.*.team_ids.*' => 'string',
            'nodes.*.direct_lead_to_owner' => 'nullable|boolean',
            'nodes.*.skip_offline_users' => 'nullable|boolean',
            'nodes.*.assign_outside_working_hours' => 'nullable|boolean',
            'nodes.*.assigned_user_id' => 'nullable|string|max:255',
            'nodes.*.trigger_flow_id' => 'nullable|uuid',
            'nodes.*.chat_status' => 'nullable|in:open,pending,solved,resolved,closed',
            'nodes.*.template_id' => 'nullable|uuid',
            'nodes.*.delay_seconds' => 'nullable|integer|min:0|max:10800',
            'nodes.*.catalog_set_ids' => 'nullable|array',
            'nodes.*.product_ids' => 'nullable|array',
            'nodes.*.notify_country_code' => 'nullable|string|max:8',
            'nodes.*.notify_phone' => 'nullable|string|max:32',
            'nodes.*.notify_message_type' => 'nullable|in:template,custom_text,text,image,video,sticker,document',
            'nodes.*.notify_template_id' => 'nullable|uuid',
            'nodes.*.notify_template_variables' => 'nullable|array',
            'nodes.*.notify_material_id' => 'nullable|uuid',
            'nodes.*.notify_fallback_template_id' => 'nullable|uuid',
            'nodes.*.notify_fallback_template_variables' => 'nullable|array',
            'nodes.*.payment_kind' => 'nullable|in:qr_code,payment_link',
            'nodes.*.payment_amount_mode' => 'nullable|in:fixed,variable',
            'nodes.*.payment_amount' => 'nullable|numeric|min:1',
            'nodes.*.payment_amount_variable' => 'nullable|string|max:255',
            'nodes.*.payment_description' => 'nullable|string|max:2048',
            'nodes.*.payment_expiry_minutes' => 'nullable|integer|min:2|max:10080',
            'nodes.*.payment_source' => 'nullable|in:create,saved',
            'nodes.*.payment_request_id' => 'nullable|uuid',
            'edges' => 'present|array',
            'edges.*.source_node_id' => 'required|string',
            'edges.*.target_node_id' => 'required|string',
            'edges.*.condition_value' => 'nullable|string|max:255',
            'edges.*.label' => 'nullable|string|max:255',
            'edges.*.sort_order' => 'nullable|integer',
        ] + $kv('nodes.*.webhook_headers') + $kv('nodes.*.webhook_body_params') + $kv('nodes.*.webhook_query_params') + VoiceFlow::rules();
    }

    /** 422 when a voice step is posted to a chat flow, or a chat-only step to a voice flow. */
    private function misplacedSteps(BotFlow $flow, array $nodes): ?JsonResponse
    {
        $wrong = array_values(array_unique(array_filter(array_column($nodes, 'node_type'), fn ($t) => is_string($t) && ! VoiceFlow::fits($t, $flow->isVoice()))));
        if (! $wrong) {
            return null;
        }
        $names = implode(', ', array_map(fn ($t) => VoiceFlow::label($t), $wrong));

        return ApiResponse::error(($flow->isVoice() ? 'These steps can\'t be used on a phone call: ' : 'These steps work only in voice flows: ').$names.'.', 422,
            ['data' => ['code' => 'WRONG_FLOW_KIND', 'nodes' => $wrong]]);
    }

    /** Plan cap on chatbots (subscriptions half). Null when allowed. */
    private function chatbotLimit(): ?JsonResponse
    {
        $service = 'App\\Services\\Subscriptions\\EntitlementService';
        if (! class_exists($service)) {
            return null;
        }
        try {
            $limit = app($service)->limitFor(Tenant::idOrFail(), 'chatbots_max');
        } catch (\Throwable) {
            return null;
        }
        if ($limit !== null && BotFlow::count() >= $limit) {
            return ApiResponse::error("You've reached your plan's chatbot limit ({$limit}). Upgrade to create more.", 403,
                ['data' => ['code' => 'PLAN_LIMIT_REACHED', 'limit' => $limit]]);
        }

        return null;
    }

    /** Node types the plan doesn't include (premium nodes on a basic plan). */
    private function blockedNodeTypes(array $nodes): ?JsonResponse
    {
        $service = 'App\\Services\\Subscriptions\\EntitlementService';
        if (! class_exists($service)) {
            return null;
        }
        $blocked = [];
        // Voice steps need a connected phone line of the workspace's own; plans don't list them.
        foreach (array_diff(array_unique(array_column($nodes, 'node_type')), BotNode::VOICE_TYPES) as $type) {
            try {
                $check = app($service)->check(Tenant::idOrFail(), 'chatbot_node:'.$type);
            } catch (\Throwable) {
                continue;
            }
            // Subscription access itself is enforced elsewhere; only the plan's node list gates here.
            if (! ($check['allowed'] ?? true) && ($check['reason'] ?? null) === 'plan_upgrade_required') {
                $blocked[] = $type;
            }
        }
        if ($blocked) {
            return ApiResponse::error("These chatbot nodes aren't available on your plan: ".implode(', ', $blocked).'. Upgrade to use them.', 403,
                ['data' => ['code' => 'PLAN_UPGRADE_REQUIRED', 'nodes' => $blocked]]);
        }

        return null;
    }
}
