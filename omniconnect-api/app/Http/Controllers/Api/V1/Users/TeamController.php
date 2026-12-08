<?php

namespace App\Http\Controllers\Api\V1\Users;

use App\Http\Controllers\Controller;
use App\Models\BusinessUser;
use App\Models\Conversation;
use App\Models\ConversationTeam;
use App\Models\Team;
use App\Models\TeamUser;
use App\Support\ApiResponse;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * /teams — inbox routing teams. Invariant: a business always has exactly one default team (new inbound chats are
 * routed to it); it is created on demand and cannot be deleted while it is the only team.
 */
class TeamController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $this->ensureDefault($request);
        $q = Team::query()->withCount('users')->with('users:users.id,users.name,users.email');
        if ($search = trim((string) $request->query('search'))) {
            $q->where('name', 'like', "%{$search}%");
        }
        $q->orderByDesc('is_default')->orderBy('name');

        return ApiResponse::paginated($q->paginate(min(max((int) $request->query('per_page', 20), 1), 100)), 'OK', fn (Team $t) => $this->format($t));
    }

    public function names(Request $request): JsonResponse
    {
        $this->ensureDefault($request);

        return ApiResponse::success(Team::orderByDesc('is_default')->orderBy('name')->get(['id', 'name', 'is_default']));
    }

    public function show(string $teamId): JsonResponse
    {
        return ApiResponse::success($this->format(Team::withCount('users')->with('users:users.id,users.name,users.email')->findOrFail($teamId)));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate($this->rules(null) + ['user_ids' => 'nullable|array', 'user_ids.*' => 'uuid']);
        $team = DB::transaction(function () use ($data, $request) {
            $isFirst = ! Team::exists();
            $team = Team::create([
                'name' => $data['name'],
                'description' => $data['description'] ?? null,
                'color' => $data['color'] ?? null,
                'is_default' => $isFirst || ! empty($data['is_default']),
                'created_by' => $request->user()->id,
            ]);
            if ($team->is_default && ! $isFirst) {
                Team::where('id', '!=', $team->id)->update(['is_default' => false]);
            }
            $this->addMembers($team, $data['user_ids'] ?? []);

            return $team;
        });

        return ApiResponse::created($this->format($team->fresh()->loadCount('users')->load('users:users.id,users.name,users.email')));
    }

    public function update(Request $request, string $teamId): JsonResponse
    {
        $team = Team::findOrFail($teamId);
        $data = $request->validate(array_map(fn ($r) => array_merge(['sometimes'], array_values(array_diff($r, ['required']))), $this->rules($team->id))
            + ['user_ids' => 'sometimes|array', 'user_ids.*' => 'uuid']);
        DB::transaction(function () use ($team, $data) {
            $team->update(array_intersect_key($data, array_flip(['name', 'description', 'color'])));
            if (! empty($data['is_default']) && ! $team->is_default) {
                Team::where('id', '!=', $team->id)->update(['is_default' => false]);
                $team->update(['is_default' => true]);
            }
            if (array_key_exists('user_ids', $data)) {
                TeamUser::where('team_id', $team->id)->whereNotIn('user_id', $data['user_ids'])->delete();
                $this->addMembers($team, $data['user_ids']);
            }
        });

        return ApiResponse::success($this->format($team->fresh()->loadCount('users')->load('users:users.id,users.name,users.email')), 'Updated');
    }

    public function destroy(string $teamId): JsonResponse
    {
        $team = Team::findOrFail($teamId);
        DB::transaction(function () use ($team) {
            if ($team->is_default) {
                $next = Team::where('id', '!=', $team->id)->orderBy('created_at')->first();
                if (! $next) {
                    throw ValidationException::withMessages(['team' => 'The default team cannot be deleted while it is the only team.']);
                }
                $next->update(['is_default' => true]);
            }
            ConversationTeam::where('team_id', $team->id)->delete();
            Conversation::where('team_id', $team->id)->update(['team_id' => null]);
            $team->delete();
        });

        return ApiResponse::success(null, 'Deleted');
    }

    public function addMembersAction(Request $request, string $teamId): JsonResponse
    {
        $data = $request->validate(['user_ids' => 'required|array|min:1', 'user_ids.*' => 'uuid']);
        $team = Team::findOrFail($teamId);
        $added = $this->addMembers($team, $data['user_ids']);

        return ApiResponse::success($this->format($team->fresh()->loadCount('users')->load('users:users.id,users.name,users.email')) + ['added' => $added], 'Members added');
    }

    public function removeMember(string $teamId, string $userId): JsonResponse
    {
        $team = Team::findOrFail($teamId);
        TeamUser::where('team_id', $team->id)->where('user_id', $userId)->delete();

        return ApiResponse::success($this->format($team->fresh()->loadCount('users')->load('users:users.id,users.name,users.email')), 'Member removed');
    }

    private function format(Team $t): array
    {
        return [
            'id' => $t->id,
            'name' => $t->name,
            'description' => $t->description,
            'color' => $t->color,
            'is_default' => (bool) $t->is_default,
            'members' => $t->relationLoaded('users') ? $t->users->map(fn ($u) => ['id' => $u->id, 'name' => $u->name, 'email' => $u->email])->values()->all() : [],
            'members_count' => (int) ($t->users_count ?? $t->users()->count()),
            'created_by' => $t->created_by,
            'created_at' => $t->created_at?->toIso8601String(),
            'updated_at' => $t->updated_at?->toIso8601String(),
        ];
    }

    private function rules(?string $ignoreId): array
    {
        return [
            'name' => ['required', 'string', 'max:100', Rule::unique('teams')->where('business_id', Tenant::id())->ignore($ignoreId)],
            'description' => ['nullable', 'string', 'max:255'],
            'color' => ['nullable', 'string', 'max:16'],
            'is_default' => ['nullable', 'boolean'],
        ];
    }

    private function addMembers(Team $team, array $userIds): int
    {
        $valid = BusinessUser::where('business_id', Tenant::idOrFail())->whereIn('user_id', $userIds)->where('is_active', true)->pluck('user_id')->all();
        $invalid = array_diff($userIds, $valid);
        if ($invalid) {
            throw ValidationException::withMessages(['user_ids' => 'Some users are not members of this business.']);
        }
        $added = 0;
        foreach ($valid as $userId) {
            $added += TeamUser::firstOrCreate(['team_id' => $team->id, 'user_id' => $userId])->wasRecentlyCreated ? 1 : 0;
        }

        return $added;
    }

    private function ensureDefault(Request $request): void
    {
        if (! Team::exists()) {
            Team::create(['name' => 'General', 'description' => 'Default team for new conversations', 'is_default' => true, 'created_by' => $request->user()->id]);
        } elseif (! Team::where('is_default', true)->exists()) {
            Team::orderBy('created_at')->first()?->update(['is_default' => true]);
        }
    }
}
