<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Controller;
use App\Models\BusinessUser;
use App\Models\User;
use App\Services\AuthService;
use App\Services\Users\MemberService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

/** GET /auth/invitation, POST /auth/invitation/accept (public, token-based). */
class InvitationController extends Controller
{
    public function __construct(private AuthService $auth) {}

    public function show(Request $request): JsonResponse
    {
        $data = $request->validate(['token' => 'required|string|max:64']);
        $m = $this->pending($data['token']);
        $inviter = $m->invited_by ? User::find($m->invited_by) : null;

        return ApiResponse::success([
            'email' => $m->user->email,
            'name' => $m->user->name,
            'business_id' => $m->business_id,
            'business_name' => $m->business?->name,
            'business_logo_url' => $m->business?->logo_url,
            'inviter_name' => $inviter?->name,
            'roles' => $m->roles ?? [],
            'user_exists' => (bool) $m->user->password,
            'expires_at' => $m->invitation_expires_at?->toIso8601String(),
        ]);
    }

    public function accept(Request $request): JsonResponse
    {
        $data = $request->validate([
            'token' => 'required|string|max:64',
            'name' => 'nullable|string|max:255',
            'password' => ['nullable', 'string', Password::min(8)->letters()->numbers()],
        ]);
        $m = $this->pending($data['token']);
        $user = $m->user;
        // The pending invite already holds a seat; refuse only if the plan now has fewer seats than members.
        app(MemberService::class)->enforceSeats($m->business, 0);

        $isNew = ! $user->password;
        if ($isNew) {
            if (empty($data['password'])) {
                throw ValidationException::withMessages(['password' => 'Choose a password to create your account.']);
            }
            $user->forceFill(['password' => $data['password'], 'is_active' => true]);
            if (! empty($data['name'])) {
                $user->name = $data['name'];
            }
        } elseif ($user->is_active === false) {
            // An existing account that was disabled stays disabled: an invitation doesn't re-enable it.
            return ApiResponse::error('Your account is disabled.', 403);
        }
        // Accepting from the emailed link proves ownership of the address.
        $user->forceFill(['is_email_verified' => true, 'email_verified_at' => $user->email_verified_at ?? now()])->save();
        $m->update(['accepted_at' => now(), 'invitation_token' => null, 'invitation_expires_at' => null, 'is_active' => true]);

        return ApiResponse::success($this->auth->issueToken($user, $m->business_id, $request) + [
            'accounts' => $this->auth->accounts($user),
        ], 'Invitation accepted');
    }

    private function pending(string $token): BusinessUser
    {
        $m = BusinessUser::with(['user', 'business'])->where('invitation_token', $token)->whereNull('accepted_at')->first();
        if (! $m || ! $m->user || ! $m->business) {
            throw ValidationException::withMessages(['token' => 'This invitation is invalid or was already used.']);
        }
        if ($m->invitation_expires_at && $m->invitation_expires_at->isPast()) {
            throw ValidationException::withMessages(['token' => 'This invitation has expired. Ask an administrator to resend it.']);
        }
        if (! $m->is_active) {
            throw ValidationException::withMessages(['token' => 'This invitation was revoked.']);
        }

        return $m;
    }
}
