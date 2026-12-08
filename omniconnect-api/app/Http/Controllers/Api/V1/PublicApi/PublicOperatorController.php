<?php

namespace App\Http\Controllers\Api\V1\PublicApi;

use App\Enums\Role;
use App\Models\BusinessUser;
use App\Models\Team;
use App\Support\ApiResponse;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Validation\Rule;

/** /public/operators + /public/teams — scope operators:read. */
class PublicOperatorController extends PublicApiController
{
    /** Roles that can own a chat (same set as the Team Inbox assignee picker). */
    public const ASSIGNABLE_ROLES = ['owner', 'administrator', 'operator'];

    /** Active members of the current business holding an assignable role. */
    public static function assignableMembers(): \Illuminate\Support\Collection
    {
        return BusinessUser::query()->with('user')
            ->where('business_id', Tenant::idOrFail())->where('is_active', true)->get()
            ->filter(fn (BusinessUser $m) => $m->user && ($m->user->is_active ?? true)
                && array_intersect((array) $m->roles, self::ASSIGNABLE_ROLES));
    }

    public static function isAssignable(?string $userId): bool
    {
        return $userId !== null && self::assignableMembers()->contains(fn ($m) => $m->user_id === $userId);
    }

    public function operators(Request $request): JsonResponse
    {
        $request->validate(['role' => ['nullable', Rule::in(Role::values())]]);
        $search = mb_strtolower(trim((string) $request->query('search', '')));
        $role = $request->query('role');

        $items = self::assignableMembers()
            ->filter(fn ($m) => ! $role || in_array($role, (array) $m->roles, true))
            ->filter(fn ($m) => $search === '' || str_contains(mb_strtolower((string) $m->user->name), $search)
                || str_contains(mb_strtolower((string) $m->user->email), $search))
            ->sortBy(fn ($m) => mb_strtolower((string) $m->user->name))
            ->map(fn ($m) => [
                'id' => $m->user->id,
                'name' => $m->user->name,
                'email' => $m->user->email,
                'roles' => array_values((array) $m->roles),
                'created_at' => $m->user->created_at,
            ])->values();

        $perPage = $this->perPage($request, 25);
        $page = max((int) $request->query('page', 1), 1);

        return ApiResponse::paginated(new LengthAwarePaginator($items->forPage($page, $perPage)->values(), $items->count(), $perPage, $page),
            'Operators fetched successfully.');
    }

    public function teams(Request $request): JsonResponse
    {
        $q = Team::query();
        if ($search = trim((string) $request->query('search', ''))) {
            $q->where('name', 'like', "%{$search}%");
        }

        return ApiResponse::paginated($q->orderBy('name')->paginate($this->perPage($request, 25)), 'Teams fetched successfully.',
            fn (Team $t) => [
                'id' => $t->id,
                'name' => $t->name,
                'description' => $t->description,
                'is_default' => (bool) ($t->is_default ?? false),
                'created_at' => $t->created_at,
            ]);
    }
}
