<?php

namespace App\Http\Controllers\Api\V1\Automation;

use App\Http\Controllers\Controller;
use App\Models\AutomationRule;
use App\Services\Rules\RuleException;
use App\Services\Rules\RuleService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** /rules — automation rule CRUD (reference: rule.controller). */
class RuleController extends Controller
{
    public function __construct(private readonly RuleService $rules) {}

    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1'],
            'perPage' => ['nullable', 'integer', 'min:1'],
            'search' => ['nullable', 'string', 'max:255'],
            'trigger_type' => ['nullable', Rule::in(AutomationRule::TRIGGER_TYPES)],
            'action_type' => ['nullable', Rule::in(AutomationRule::ACTION_TYPES)],
        ]);
        $this->rules->ensureBuiltIns($request->user()?->id);
        $perPage = min(max((int) $request->query('per_page', $request->query('perPage', 20)), 1), 100);

        return ApiResponse::paginated(
            $this->rules->paginate($request->only(['search', 'trigger_type', 'action_type', 'is_active', 'sort', 'order']), $perPage),
            'Rules retrieved successfully'
        );
    }

    public function show(string $ruleId): JsonResponse
    {
        $rule = $this->rules->find($ruleId);

        return $rule
            ? ApiResponse::success($rule, 'Rule retrieved successfully')
            : ApiResponse::error('Rule not found', 404);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate($this->rulesFor(true));

        return $this->guard(fn () => ApiResponse::created($this->rules->create($data, $request->user()?->id), 'Rule created successfully'));
    }

    public function update(Request $request, string $ruleId): JsonResponse
    {
        $rule = $this->rules->find($ruleId);
        if (! $rule) {
            return ApiResponse::error('Rule not found', 404);
        }
        $data = $request->validate($this->rulesFor(false));

        return $this->guard(fn () => ApiResponse::success($this->rules->update($rule, $data), 'Rule updated successfully'));
    }

    public function toggle(Request $request, string $ruleId): JsonResponse
    {
        $data = $request->validate(['is_active' => ['required', 'boolean']]);
        $rule = $this->rules->find($ruleId);
        if (! $rule) {
            return ApiResponse::error('Rule not found', 404);
        }

        return ApiResponse::success($this->rules->toggle($rule, (bool) $data['is_active']), 'Rule status updated successfully');
    }

    public function duplicate(Request $request, string $ruleId): JsonResponse
    {
        $rule = $this->rules->find($ruleId);
        if (! $rule) {
            return ApiResponse::error('Rule not found', 404);
        }

        return ApiResponse::created($this->rules->duplicate($rule, $request->user()?->id), 'Rule duplicated successfully');
    }

    public function destroy(string $ruleId): JsonResponse
    {
        $rule = $this->rules->find($ruleId);
        if (! $rule) {
            return ApiResponse::error('Rule not found', 404);
        }

        return $this->guard(function () use ($rule) {
            $this->rules->delete($rule);

            return ApiResponse::success(null, 'Rule deleted successfully');
        });
    }

    private function rulesFor(bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';

        return [
            'name' => [$req, 'string', 'max:255', 'regex:/\S/'],
            'trigger_type' => [$req, 'string', Rule::in(AutomationRule::TRIGGER_TYPES)],
            'attribute_key_id' => ['sometimes', 'nullable', 'uuid'],
            'filter_conditions' => ['sometimes', 'nullable', 'array'],
            'action_type' => [$req, 'string', Rule::in(AutomationRule::ACTION_TYPES)],
            'action_config' => ['sometimes', 'nullable', 'array'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    private function guard(callable $fn): JsonResponse
    {
        try {
            return $fn();
        } catch (RuleException $e) {
            return ApiResponse::error($e->getMessage(), $e->status, $e->errorCode ? ['code' => $e->errorCode] : []);
        }
    }
}
