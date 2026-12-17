<?php

namespace App\Http\Controllers\Api\V1\AI;

use App\Exceptions\AiProviderKeyException;
use App\Http\Controllers\Controller;
use App\Models\BotNode;
use App\Models\Conversation;
use App\Services\AI\AiAgentException;
use App\Services\AI\AiAgentService;
use App\Services\AI\AiCopywriterService;
use App\Services\AI\AiFlowService;
use App\Services\AI\AiImageService;
use App\Services\Subscriptions\PlanLimitException;
use App\Support\ApiResponse;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

/**
 * /ai — image generation, campaign copy, compliance check, flow generator and the AI agent
 * (reference: ai.controller + ai-agent.controller). Text features run on Claude.
 */
class AiController extends Controller
{
    private const NOT_CONFIGURED = 'AI is not configured on the server.';

    /**
     * Which AI features this server can run, so the UI hides or explains AI actions instead of
     * surfacing a 501. Text features (copy, compliance, flows, agent, summaries) share one provider.
     */
    public function status(): JsonResponse
    {
        $text = AiAgentService::isConfigured();

        return ApiResponse::success([
            'configured' => $text,
            'image_configured' => AiImageService::isConfigured(),
            'features' => [
                'campaign_copy' => $text,
                'compliance_check' => $text,
                'generate_flow' => $text,
                'agent' => $text,
                'suggest_reply' => $text,
                'conversation_summary' => $text,
                'generate_image' => AiImageService::isConfigured(),
            ],
        ], 'AI status retrieved.');
    }

    public function generateImage(Request $request, AiImageService $images): JsonResponse
    {
        $data = $request->validate(['prompt' => ['required', 'string', 'max:2000', 'regex:/\S/']]);
        if (! AiImageService::isConfigured()) {
            return ApiResponse::error('AI image generation is not configured on the server.', 501);
        }

        return $this->guard(fn () => ApiResponse::success($images->generate($data['prompt']), 'Image generated.'), 'Failed to generate image.');
    }

    public function campaignCopy(Request $request, AiCopywriterService $copy): JsonResponse
    {
        $data = $request->validate([
            'brief' => ['required', 'string', 'regex:/\S/'],
            'category' => ['nullable', 'string', Rule::in(AiCopywriterService::CATEGORIES)],
            'tone' => ['nullable', 'string', Rule::in(AiCopywriterService::TONES)],
            'language' => ['nullable', 'string', 'max:15'],
        ]);
        if (! AiCopywriterService::isConfigured()) {
            return ApiResponse::error('AI copywriter is not configured on the server.', 501);
        }

        return $this->guard(fn () => ApiResponse::success(
            $copy->generateCampaignCopy($data['brief'], $data['category'] ?? null, $data['tone'] ?? null, $data['language'] ?? null),
            'Copy generated.'
        ), 'Failed to generate copy.');
    }

    public function complianceCheck(Request $request, AiCopywriterService $copy): JsonResponse
    {
        $data = $request->validate([
            'body' => ['nullable', 'string'],
            'category' => ['nullable', 'string', Rule::in(AiCopywriterService::CATEGORIES)],
        ]);
        // Not configured → "compliant" so the template editor stays quiet (reference behaviour).
        if (! AiCopywriterService::isConfigured()) {
            return ApiResponse::success(['available' => false, 'compliant' => true, 'issues' => []], 'AI compliance check is not configured.');
        }

        return $this->guard(fn () => ApiResponse::success($copy->checkCompliance($data['body'] ?? '', $data['category'] ?? null), 'Compliance checked.'), 'Failed to check compliance.');
    }

    public function generateFlow(Request $request, AiFlowService $flows): JsonResponse
    {
        $data = $request->validate([
            'goal' => ['required', 'string', 'regex:/\S/'],
            'language' => ['nullable', 'string', 'max:15'],
        ]);
        if (! AiFlowService::isConfigured()) {
            return ApiResponse::success(['available' => false, 'nodes' => [], 'edges' => []], 'AI flow generator is not configured.');
        }

        return $this->guard(fn () => ApiResponse::success($flows->generate($data['goal'], $data['language'] ?? null), 'Flow generated.'), 'Failed to generate flow.');
    }

    /** The builder's copilot: the whole graph with the asked change. Nothing is saved. */
    public function editFlow(Request $request, AiFlowService $flows): JsonResponse
    {
        $data = $request->validate([
            'instruction' => ['required', 'string', 'max:'.AiFlowService::MAX_INPUT_CHARS, 'regex:/\S/'],
            'nodes' => ['present', 'array', 'max:'.AiFlowService::MAX_EDIT_NODES],
            'nodes.*.client_id' => ['required', 'string', 'max:64'],
            'nodes.*.node_type' => ['required', Rule::in(BotNode::TYPES)],
            'edges' => ['present', 'array', 'max:300'],
            'edges.*.source_node_id' => ['required', 'string'],
            'edges.*.target_node_id' => ['required', 'string'],
            'edges.*.condition_value' => ['nullable', 'string', 'max:255'],
        ], ['nodes.max' => 'The AI can change chatbots of up to '.AiFlowService::MAX_EDIT_NODES.' steps.']);
        if (! AiFlowService::isConfigured()) {
            return ApiResponse::success(['available' => false, 'nodes' => [], 'edges' => []], 'AI flow generator is not configured.');
        }

        return $this->guard(fn () => ApiResponse::success($flows->edit($data['instruction'], $request->input('nodes'), $data['edges']), 'Flow changed.'), 'Failed to change the flow.');
    }

    // ─── AI agent ───────────────────────────────────────────────────────────

    public function getKnowledge(AiAgentService $agent): JsonResponse
    {
        return ApiResponse::success([
            'available' => AiAgentService::isConfigured(),
            'knowledge' => $agent->getKnowledge(),
            'knowledge_base_entries' => $agent->activeEntryCount(),
        ], 'Knowledge retrieved.');
    }

    public function saveKnowledge(Request $request, AiAgentService $agent): JsonResponse
    {
        $data = $request->validate([
            'content' => ['required', 'string', 'regex:/\S/'],
            'fileName' => ['nullable', 'string', 'max:255'],
            'file_name' => ['nullable', 'string', 'max:255'],
        ]);
        $knowledge = $agent->saveKnowledge($request->user(), $data['content'], $data['file_name'] ?? $data['fileName'] ?? null);

        return ApiResponse::success(['knowledge' => $knowledge], 'Knowledge saved.');
    }

    public function deleteKnowledge(AiAgentService $agent): JsonResponse
    {
        return ApiResponse::success(['removed' => $agent->deleteKnowledge()], 'Knowledge cleared.');
    }

    public function ask(Request $request, AiAgentService $agent): JsonResponse
    {
        $data = $request->validate([
            'question' => ['required', 'string', 'regex:/\S/'],
            'history' => ['nullable', 'array', 'max:50'],
            'history.*.role' => ['required_with:history', 'string', Rule::in(['user', 'assistant'])],
            'history.*.content' => ['required_with:history', 'string'],
            'ai_chatbot_id' => ['nullable', 'uuid'],
        ]);
        if (! AiAgentService::isConfigured()) {
            return ApiResponse::success(['available' => false, 'hasKnowledge' => false, 'answer' => ''], 'AI agent is not configured.');
        }

        return $this->guard(
            fn () => ApiResponse::success(['available' => true] + $agent->ask($data['question'], $data['history'] ?? [], $data['ai_chatbot_id'] ?? null), 'Answer generated.'),
            'Failed to answer the question.'
        );
    }

    public function triggerConversation(Request $request, AiAgentService $agent): JsonResponse
    {
        $data = $request->validate(['conversation_id' => ['required', 'uuid'], 'ai_chatbot_id' => ['nullable', 'uuid']]);
        if (! AiAgentService::isConfigured()) {
            return ApiResponse::error('The AI agent is not configured.', 501);
        }
        $conversation = Conversation::query()->accessibleBy($request->user())->find($data['conversation_id']);
        if (! $conversation) {
            return ApiResponse::error('Conversation not found.', 404);
        }

        return $this->guard(function () use ($agent, $conversation, $data) {
            $agent->startManually($conversation, $data['ai_chatbot_id'] ?? null);

            return ApiResponse::success(null, 'AI agent started for the conversation.');
        }, 'Failed to start the AI agent.');
    }

    public function suggestReply(Request $request, AiAgentService $agent): JsonResponse
    {
        $data = $request->validate(['conversation_id' => ['required', 'uuid']]);
        $conversation = Conversation::query()->accessibleBy($request->user())->find($data['conversation_id']);
        if (! $conversation) {
            return ApiResponse::error('Conversation not found.', 404);
        }

        return $this->guard(fn () => ApiResponse::success($agent->suggestReply($conversation), 'Suggestion generated.'), 'Failed to suggest a reply.');
    }

    /** Rewrite the agent's draft in another tone. */
    public function rewrite(Request $request, AiAgentService $agent): JsonResponse
    {
        $data = $request->validate([
            'text' => ['required', 'string', 'max:4096'],
            'tone' => ['required', Rule::in(array_keys(AiAgentService::TONES))],
        ]);
        if (! AiAgentService::isConfigured()) {
            return ApiResponse::error(self::NOT_CONFIGURED, 501);
        }

        return $this->guard(function () use ($agent, $data) {
            $text = $agent->rewrite($data['text'], $data['tone']);

            return $text === '' ? ApiResponse::error('Failed to rewrite the draft.', 502) : ApiResponse::success(['text' => $text], 'Draft rewritten.');
        }, 'Failed to rewrite the draft.');
    }

    /** Map service failures to envelopes: plan limits and AiAgentException keep their status, anything else → 502. */
    private function guard(callable $fn, string $fallback): JsonResponse
    {
        try {
            return $fn();
        } catch (PlanLimitException|ModelNotFoundException $e) {
            throw $e;
        } catch (AiAgentException|AiProviderKeyException $e) {
            return ApiResponse::error($e->getMessage(), $e->status);
        } catch (\Throwable $e) {
            Log::warning('[ai] request failed', ['error' => $e->getMessage()]);

            return ApiResponse::error($fallback, 502);
        }
    }
}
