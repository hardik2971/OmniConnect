<?php

namespace App\Http\Controllers\Api\V1\AI;

use App\Http\Controllers\Api\V1\CrudController;
use App\Models\AiChatbot;
use App\Models\AiChatbotLog;
use App\Models\AutomationRule;
use App\Models\BotNode;
use App\Models\Conversation;
use App\Support\ApiResponse;
use App\Support\Tenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** /ai/chatbots — AI agents, each with its own instructions, knowledge base and history. */
class AiChatbotController extends CrudController
{
    protected string $model = AiChatbot::class;

    protected array $searchable = ['name', 'description'];

    protected array $filterable = ['is_active'];

    protected array $with = ['knowledgeBase:id,name'];

    protected function query(Request $request): Builder
    {
        // Where each agent is in use: chatbots with an "AI agent" step and phone agents answering from its knowledge.
        return parent::query($request)->withCount(['logs as replies_count' => fn ($q) => $q->where('status', 'replied')])->withMax('logs', 'created_at')
            ->withCount(['voiceBots as voice_bots_count'])
            ->selectSub(BotNode::withoutGlobalScopes()->selectRaw('COUNT(DISTINCT flow_id)')->whereColumn('bot_nodes.ai_chatbot_id', 'ai_chatbots.id'), 'flows_count');
    }

    protected function storeRules(Request $request): array
    {
        return [
            'name' => ['required', 'string', 'max:255', Rule::unique('ai_chatbots', 'name')->where('business_id', Tenant::idOrFail())->ignore($request->route('id'))],
            'description' => ['nullable', 'string', 'max:1000'],
            'instructions' => ['nullable', 'string', 'max:8000'],
            'temperature' => ['numeric', 'between:0,1'],
            'knowledge_base_id' => ['nullable', 'uuid', Rule::exists('knowledge_bases', 'id')->where('business_id', Tenant::idOrFail())],
            'store_data_enabled' => ['boolean'],
            'is_active' => ['boolean'],
            'is_default' => ['boolean'],
        ];
    }

    protected function beforeSave(Request $request, Model $record, array $data): array
    {
        return $record->exists ? $data : $data + ['created_by' => $request->user()->id];
    }

    protected function afterSave(Request $request, Model $record, bool $created): void
    {
        if ($record->is_default) {
            AiChatbot::query()->whereKeyNot($record->id)->where('is_default', true)->update(['is_default' => false]);
        }
    }

    /** @var array<string, int>|null rules that hand chats to each agent, loaded once per request */
    private ?array $ruleCounts = null;

    /** Rules keep the agent id inside action_config JSON, so they are counted in PHP (one query for the whole page). */
    private function ruleCount(string $botId): int
    {
        $this->ruleCounts ??= AutomationRule::query()->where('action_type', AutomationRule::ACTION_START_AI_AGENT)->pluck('action_config')
            ->map(fn ($c) => ((array) $c)['ai_chatbot_id'] ?? null)->filter()->countBy()->all();

        return $this->ruleCounts[$botId] ?? 0;
    }

    protected function transform(Model $record): array
    {
        return [
            'id' => $record->id, 'name' => $record->name, 'description' => $record->description, 'instructions' => $record->instructions,
            'temperature' => (float) $record->temperature, 'knowledge_base_id' => $record->knowledge_base_id, 'knowledge_base_name' => $record->knowledgeBase?->name,
            'store_data_enabled' => $record->store_data_enabled, 'is_active' => $record->is_active, 'is_default' => $record->is_default,
            'replies_count' => (int) ($record->replies_count ?? 0), 'last_used_at' => $record->logs_max_created_at ?? null,
            'used_in' => ['rules' => $this->ruleCount($record->id), 'flows' => (int) ($record->flows_count ?? 0), 'voice_bots' => (int) ($record->voice_bots_count ?? 0)],
            'created_at' => $record->created_at?->toIso8601String(), 'updated_at' => $record->updated_at?->toIso8601String(),
        ];
    }

    /** Its chats go back to the team: another agent must not take over a chat nobody gave it. */
    public function destroy(Request $request, string $id): JsonResponse
    {
        $bot = AiChatbot::query()->findOrFail($id);
        Conversation::query()->where('ai_chatbot_id', $bot->id)->update(['ai_agent_active' => false, 'ai_chatbot_id' => null]);
        $bot->delete();

        return ApiResponse::success(null, 'Deleted');
    }

    /** The rules and chatbots that hand chats to this agent. */
    public function usage(string $id): JsonResponse
    {
        $bot = AiChatbot::query()->findOrFail($id);
        $rules = AutomationRule::query()->where('action_type', AutomationRule::ACTION_START_AI_AGENT)->get(['id', 'name', 'action_config'])
            ->filter(fn ($r) => (((array) $r->action_config)['ai_chatbot_id'] ?? null) === $bot->id);
        $flows = BotNode::query()->where('ai_chatbot_id', $bot->id)->with('flow:id,name')->get()->pluck('flow')->filter()->unique('id');

        return ApiResponse::success([
            'rules' => $rules->map(fn ($r) => ['id' => $r->id, 'name' => $r->name])->values(),
            'flows' => $flows->map(fn ($f) => ['id' => $f->id, 'name' => $f->name])->values(),
            'open_chats' => Conversation::query()->where('ai_chatbot_id', $bot->id)->where('ai_agent_active', true)->count(),
        ]);
    }

    /** What customers asked and what was answered; id "all" includes chats without a chosen agent. */
    public function logs(Request $request, string $id): JsonResponse
    {
        $f = $request->validate(['status' => ['nullable', Rule::in(AiChatbotLog::STATUSES)], 'search' => 'nullable|string|max:100', 'per_page' => 'nullable|integer|between:1,100']);
        $q = AiChatbotLog::query()->with('conversation.contact:id,name,wa_id')
            ->when($id !== 'all', fn ($w) => $w->where('ai_chatbot_id', AiChatbot::query()->findOrFail($id)->id))
            ->when($f['status'] ?? null, fn ($w, $s) => $w->where('status', $s))
            ->when(trim((string) ($f['search'] ?? '')), fn ($w, $s) => $w->where(fn ($x) => $x->where('question', 'like', "%{$s}%")->orWhere('answer', 'like', "%{$s}%")));

        return ApiResponse::paginated($q->orderByDesc('created_at')->orderByDesc('id')->paginate((int) ($f['per_page'] ?? 20)), 'OK', fn (AiChatbotLog $l) => [
            'id' => $l->id, 'status' => $l->status, 'question' => $l->question, 'answer' => $l->answer, 'error' => $l->error, 'sources' => $l->sources ?? [],
            'model' => $l->model, 'duration_ms' => $l->duration_ms, 'input_tokens' => $l->input_tokens, 'output_tokens' => $l->output_tokens,
            'conversation_id' => $l->conversation_id, 'contact_name' => $l->conversation?->contact?->name, 'created_at' => $l->created_at?->toIso8601String(),
        ]);
    }

    public function names(Request $request): JsonResponse
    {
        return ApiResponse::success(AiChatbot::query()->orderBy('name')->get(['id', 'name', 'is_active', 'is_default']));
    }
}
