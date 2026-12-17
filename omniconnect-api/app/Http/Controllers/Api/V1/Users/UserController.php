<?php

namespace App\Http\Controllers\Api\V1\Users;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\BusinessUser;
use App\Models\User;
use App\Services\Inbox\ChannelAccess;
use App\Services\Users\MemberService;
use App\Support\ApiResponse;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

/** /users — members of the active business. */
class UserController extends Controller
{
    public function __construct(private MemberService $members) {}

    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'status' => 'nullable|in:active,invited,disabled',
            'role' => 'nullable|string|max:32',
            'search' => 'nullable|string|max:100',
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);
        $business = $this->business();
        $q = BusinessUser::with('user')->where('business_id', $business->id)
            ->join('users', 'users.id', '=', 'business_user.user_id')->select('business_user.*');
        if ($search = trim((string) $request->query('search'))) {
            $q->where(fn ($w) => $w->where('users.name', 'like', "%{$search}%")->orWhere('users.email', 'like', "%{$search}%"));
        }
        match ($request->query('status')) {
            'active' => $q->where('business_user.is_active', true)->whereNotNull('accepted_at'),
            'invited' => $q->whereNull('accepted_at'),
            'disabled' => $q->where('business_user.is_active', false),
            default => null,
        };
        if ($role = $request->query('role')) {
            $q->where('business_user.roles', 'like', '%"'.addcslashes($role, '%_\\"').'"%');
        }
        $sort = in_array($request->query('sort'), ['name', 'email', 'created_at'], true) ? $request->query('sort') : 'created_at';
        $q->orderBy($sort === 'created_at' ? 'business_user.created_at' : 'users.'.$sort, $request->query('order') === 'desc' ? 'desc' : 'asc');

        return ApiResponse::paginated($q->paginate(min(max((int) $request->query('per_page', 20), 1), 100)), 'OK',
            fn (BusinessUser $m) => $this->members->format($m, $business));
    }

    public function names(): JsonResponse
    {
        $rows = BusinessUser::with('user:id,name,email')->where('business_id', Tenant::idOrFail())
            ->where('is_active', true)->whereNotNull('accepted_at')->get()
            ->filter(fn ($m) => $m->user)
            ->map(fn ($m) => ['id' => $m->user->id, 'name' => $m->user->name, 'email' => $m->user->email, 'roles' => $m->roles])
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->values();

        return ApiResponse::success($rows);
    }

    /** GET /users/channel-options — the channels a member can be limited to (team settings). */
    public function channelOptions(ChannelAccess $access): JsonResponse
    {
        return ApiResponse::success($access->options());
    }

    /** GET /users/me — the signed-in member's own profile (any role). */
    public function me(Request $request): JsonResponse
    {
        return ApiResponse::success($this->members->format($this->membership($request->user()->id), $this->business()));
    }

    /**
     * PATCH /users/me {name?, phone?, country_code?} — any role edits their own profile.
     * Password: PUT /auth/change-password; photo: POST/DELETE /users/profile-picture.
     */
    public function updateMe(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => 'sometimes|string|min:2|max:255',
            'phone' => ['sometimes', 'nullable', 'string', 'max:20', 'regex:/^[0-9+\-\s()]*$/'],
            'country_code' => 'sometimes|nullable|string|max:10',
            'language' => ['sometimes', 'required', Rule::in(User::LANGUAGES)],
        ]);
        $user = $request->user();
        $patch = array_intersect_key($data, ['language' => true]);
        if (array_key_exists('name', $data)) {
            $patch['name'] = trim($data['name']);
        }
        if (array_key_exists('phone', $data)) {
            $patch['phone_number'] = $data['phone'] !== null && trim($data['phone']) !== '' ? trim($data['phone']) : null;
        }
        if (array_key_exists('country_code', $data)) {
            $patch['country_code'] = $data['country_code'] ?: null;
        }
        if ($patch) {
            $user->update($patch);
        }

        return ApiResponse::success($this->members->format($this->membership($user->id), $this->business()), 'Profile saved');
    }

    public function show(string $id): JsonResponse
    {
        return ApiResponse::success($this->members->format($this->membership($id), $this->business()));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|email|max:255',
            'roles' => 'required|array|min:1',
            'roles.*' => 'string|max:32',
            'phone' => 'nullable|string|max:20',
            'country_code' => 'nullable|string|max:10',
            'password' => ['nullable', 'string', Password::min(8)->letters()->numbers()],
            'team_ids' => 'nullable|array',
            'team_ids.*' => 'uuid',
            'channel_access' => 'nullable|array|max:100',
            'channel_access.*' => 'string|max:64',
        ]);
        $membership = $this->members->invite($this->business(), $data, $request->user());

        return ApiResponse::created($this->members->format($membership->fresh(['user']), $this->business()),
            $membership->accepted_at ? 'User added' : 'Invitation sent');
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $data = $request->validate([
            'roles' => 'sometimes|array|min:1',
            'roles.*' => 'string|max:32',
            'is_active' => 'sometimes|boolean',
            'name' => 'sometimes|string|max:255',
            'phone' => 'sometimes|nullable|string|max:20',
            'resend_invitation' => 'sometimes|boolean',
            'channel_access' => 'sometimes|nullable|array|max:100',
            'channel_access.*' => 'string|max:64',
        ]);
        $business = $this->business();
        $m = $this->membership($id);
        // The edit dialog re-sends unchanged fields; only real changes are applied (and checked).
        if (isset($data['roles'])) {
            $current = (array) ($m->roles ?? []);
            $next = (array) $data['roles'];
            if (array_diff($next, $current) || array_diff($current, $next)) {
                $this->members->updateRoles($business, $m, $data['roles'], $request->user());
            }
        }
        if (array_key_exists('channel_access', $data)) {
            $next = $data['channel_access'] ?: null;
            $current = $m->channel_access ?: null;
            if ($next === null ? $current !== null : ($current === null || array_diff($next, $current) || array_diff($current, $next))) {
                $this->members->updateChannelAccess($business, $m, $next, $request->user());
            }
        }
        if (array_key_exists('is_active', $data)) {
            if ($business->owner_user_id === $m->user_id || $m->user_id === $request->user()->id) {
                throw ValidationException::withMessages(['is_active' => 'You cannot disable the owner or yourself.']);
            }
            if ($data['is_active'] && ! $m->is_active) {
                // Re-activating a disabled member takes a seat back.
                $this->members->enforceSeats($business, 1);
            }
            $m->update(['is_active' => $data['is_active']]);
            if (! $data['is_active']) {
                $this->members->logoutSessions($business, $m->user_id);
            }
        }
        // Profile fields only for users who belong to this business alone (they are global to the account).
        $profile = array_filter(['name' => isset($data['name']) ? trim($data['name']) : null, 'phone_number' => $data['phone'] ?? null], fn ($v) => $v !== null);
        $profile = array_filter($profile, fn ($v, $k) => (string) $m->user?->{$k} !== (string) $v, ARRAY_FILTER_USE_BOTH);
        if ($profile) {
            if (BusinessUser::where('user_id', $m->user_id)->where('business_id', '!=', $business->id)->exists() && $m->user_id !== $request->user()->id) {
                throw ValidationException::withMessages(['name' => 'This user belongs to other businesses; only they can edit their profile.']);
            }
            $m->user->update($profile);
        }
        if (! empty($data['resend_invitation'])) {
            $this->members->resendInvitation($business, $m, $request->user());
        }

        return ApiResponse::success($this->members->format($m->fresh(['user']), $business), 'Updated');
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        $this->members->remove($this->business(), $this->membership($id), $request->user());

        return ApiResponse::success(null, 'User removed');
    }

    public function resetPassword(string $id): JsonResponse
    {
        $this->members->resetPassword($this->business(), $this->membership($id));

        return ApiResponse::success(null, 'A temporary password was emailed to the user.');
    }

    /** POST /users/{id}/resend-invitation — new token + e-mail for a pending invite. */
    public function resendInvitation(Request $request, string $id): JsonResponse
    {
        $business = $this->business();
        $m = $this->membership($id);
        $this->members->resendInvitation($business, $m, $request->user());

        return ApiResponse::success($this->members->format($m->fresh(['user']), $business), 'Invitation sent');
    }

    public function logoutSessions(string $id): JsonResponse
    {
        $count = $this->members->logoutSessions($this->business(), $this->membership($id)->user_id);

        return ApiResponse::success(['revoked' => $count], 'Sessions signed out');
    }

    public function transferOwnership(Request $request): JsonResponse
    {
        $data = $request->validate(['user_id' => 'required|uuid', 'password' => 'nullable|string']);
        $user = $request->user();
        if ($user->password && (! isset($data['password']) || ! Hash::check($data['password'], $user->password))) {
            throw ValidationException::withMessages(['password' => 'Confirm with your current password.']);
        }
        $this->members->transferOwnership($this->business(), $user, $data['user_id']);

        return ApiResponse::success(null, 'Ownership transferred');
    }

    public function uploadPicture(Request $request): JsonResponse
    {
        $request->validate(['file' => 'required|image|mimes:jpg,jpeg,png,webp|max:5120']);
        $user = $request->user();
        $this->deleteAvatar($user->avatar_url);
        $path = $request->file('file')->storeAs('avatars/'.$user->id, Str::random(16).'.'.$request->file('file')->extension(), 'public');
        $user->update(['avatar_url' => Storage::disk('public')->url($path)]);

        return ApiResponse::success(['url' => $user->avatar_url], 'Profile picture updated');
    }

    public function removePicture(Request $request): JsonResponse
    {
        $user = $request->user();
        $this->deleteAvatar($user->avatar_url);
        $user->update(['avatar_url' => null]);

        return ApiResponse::success(null, 'Profile picture removed');
    }

    private function deleteAvatar(?string $url): void
    {
        $prefix = rtrim(Storage::disk('public')->url(''), '/').'/';
        if ($url && str_starts_with($url, $prefix)) {
            Storage::disk('public')->delete(substr($url, strlen($prefix)));
        }
    }

    private function business(): Business
    {
        return Business::findOrFail(Tenant::idOrFail());
    }

    private function membership(string $userId): BusinessUser
    {
        return BusinessUser::with('user')->where('business_id', Tenant::idOrFail())->where('user_id', $userId)->firstOrFail();
    }
}
