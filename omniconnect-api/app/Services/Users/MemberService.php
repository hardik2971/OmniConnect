<?php

namespace App\Services\Users;

use App\Enums\Role;
use App\Mail\InvitationMail;
use App\Models\Business;
use App\Models\BusinessUser;
use App\Models\Conversation;
use App\Models\Team;
use App\Models\TeamUser;
use App\Models\User;
use App\Services\Inbox\ChannelAccess;
use App\Services\Inbox\ConversationService;
use App\Services\Subscriptions\EntitlementService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Business members: invitations, roles, ownership transfer, removal. */
class MemberService
{
    public const INVITATION_DAYS = 7;

    public function format(BusinessUser $m, ?Business $business = null): array
    {
        $u = $m->user;
        $business ??= $m->business;
        $status = ! $m->is_active ? 'disabled' : ($m->accepted_at ? ($u?->is_active === false ? 'disabled' : 'active') : 'invited');

        return [
            'id' => $u?->id,
            'membership_id' => $m->id,
            'name' => $u?->name,
            'email' => $u?->email,
            'phone' => $u?->phone_number,
            'country_code' => $u?->country_code,
            'language' => $u?->language,
            'avatar_url' => $u?->avatar_url,
            'profile_picture' => $u?->avatar_url,
            'roles' => $m->roles ?? [],
            'channel_access' => $m->channel_access, // null = every channel
            'status' => $status,
            'is_owner' => $business && $business->owner_user_id === $u?->id,
            'two_factor_enabled' => (bool) $business?->two_factor_enabled,
            'invitation_expires_at' => $m->accepted_at ? null : $m->invitation_expires_at?->toIso8601String(),
            'last_login_at' => $u?->last_login_at?->toIso8601String(),
            'teams' => $u ? $u->teams()->where('teams.business_id', $m->business_id)->get(['teams.id', 'teams.name'])->map(fn ($t) => ['id' => $t->id, 'name' => $t->name])->all() : [],
            'created_at' => $m->created_at?->toIso8601String(),
        ];
    }

    /** Invites (or directly adds, when a password is given for a new user) a member. */
    public function invite(Business $business, array $data, User $inviter): BusinessUser
    {
        $roles = $this->cleanRoles($data['roles']);
        $email = strtolower(trim($data['email']));

        // Plan seat cap (reference addUser): every active membership — owner and pending invites
        // included — holds a seat. Re-inviting someone who already holds one needs no new seat.
        $existingUserId = User::where('email', $email)->value('id');
        $alreadySeated = $existingUserId && BusinessUser::where('business_id', $business->id)
            ->where('user_id', $existingUserId)->where('is_active', true)->exists();
        if (! $alreadySeated) {
            $this->enforceSeats($business, 1);
        }

        return DB::transaction(function () use ($business, $data, $inviter, $roles, $email) {
            $user = User::where('email', $email)->first();
            $direct = false;
            if (! $user) {
                $direct = ! empty($data['password']);
                $user = User::create([
                    'name' => $data['name'],
                    'email' => $email,
                    'password' => $data['password'] ?? null,
                    'country_code' => $data['country_code'] ?? null,
                    'phone_number' => $data['phone'] ?? null,
                    'is_email_verified' => false,
                ]);
            }
            $existing = BusinessUser::where('business_id', $business->id)->where('user_id', $user->id)->first();
            if ($existing && $existing->accepted_at) {
                throw ValidationException::withMessages(['email' => 'This person is already a member of the business.']);
            }
            $membership = $existing ?? new BusinessUser(['business_id' => $business->id, 'user_id' => $user->id]);
            $membership->fill([
                'roles' => $roles,
                'is_active' => true,
                'channel_access' => app(ChannelAccess::class)->clean($data['channel_access'] ?? null),
                'invited_by' => $inviter->id,
                'invitation_token' => $direct ? null : Str::random(48),
                'invitation_expires_at' => $direct ? null : now()->addDays(self::INVITATION_DAYS),
                'accepted_at' => $direct ? now() : null,
            ])->save();

            if (! empty($data['team_ids'])) {
                foreach (Team::whereIn('id', (array) $data['team_ids'])->pluck('id') as $teamId) {
                    TeamUser::firstOrCreate(['team_id' => $teamId, 'user_id' => $user->id]);
                }
            }

            DB::afterCommit(fn () => $this->sendInvitationMail($business, $membership->fresh(['user']), $inviter, $direct));

            return $membership;
        });
    }

    public function resendInvitation(Business $business, BusinessUser $m, User $inviter): void
    {
        if ($m->accepted_at) {
            throw ValidationException::withMessages(['user' => 'This member has already joined.']);
        }
        if (! $m->is_active) {
            throw ValidationException::withMessages(['user' => 'This invitation was revoked. Re-enable the member first.']);
        }
        $m->update(['invitation_token' => Str::random(48), 'invitation_expires_at' => now()->addDays(self::INVITATION_DAYS)]);
        $this->sendInvitationMail($business, $m->fresh(['user']), $inviter, false);
    }

    public function invitationUrl(string $token): string
    {
        return rtrim((string) config('services.frontend_url'), '/').'/accept-invite?token='.urlencode($token);
    }

    public function updateRoles(Business $business, BusinessUser $m, array $roles, User $actor): BusinessUser
    {
        if ($business->owner_user_id === $m->user_id) {
            throw ValidationException::withMessages(['roles' => 'The owner\'s roles cannot be changed. Transfer ownership first.']);
        }
        $roles = $this->cleanRoles($roles);
        $m->update(['roles' => $roles]);
        if (! array_intersect($roles, array_merge(Role::superRoles(), ['operator']))) {
            // Lost inbox access: their chats go back to the bot.
            app(ConversationService::class)->reassignUserConversationsToBot($m->user_id, $actor);
        }

        return $m;
    }

    /**
     * Limits a member to some channels (null or [] = every channel). Chats they hold on channels they lose go back to
     * the bot, like when a member loses inbox access.
     */
    public function updateChannelAccess(Business $business, BusinessUser $m, ?array $keys, User $actor): BusinessUser
    {
        $access = app(ChannelAccess::class);
        $keys = $access->clean($keys);
        if ($keys !== null && $business->owner_user_id === $m->user_id) {
            throw ValidationException::withMessages(['channel_access' => 'The owner always has every channel.']);
        }
        $m->update(['channel_access' => $keys]);
        $access->forget();
        $user = $m->user;
        if ($keys !== null && $user) {
            $conversations = app(ConversationService::class);
            Conversation::where('assignee_id', $m->user_id)->get()
                ->reject(fn (Conversation $c) => $access->canAccess($user, $c))
                ->each(fn (Conversation $c) => $conversations->assign($c, null, null, true, $actor));
        }

        return $m;
    }

    public function transferOwnership(Business $business, User $owner, string $newOwnerId): void
    {
        if ($business->owner_user_id !== $owner->id) {
            throw ValidationException::withMessages(['user_id' => 'Only the owner can transfer ownership.']);
        }
        $target = BusinessUser::where('business_id', $business->id)->where('user_id', $newOwnerId)->where('is_active', true)->whereNotNull('accepted_at')->first();
        if (! $target || $newOwnerId === $owner->id) {
            throw ValidationException::withMessages(['user_id' => 'Choose another active member who has joined the business.']);
        }
        DB::transaction(function () use ($business, $owner, $target) {
            $business->update(['owner_user_id' => $target->user_id]);
            $target->update(['roles' => [Role::Owner->value]]);
            BusinessUser::where('business_id', $business->id)->where('user_id', $owner->id)->update(['roles' => json_encode([Role::Administrator->value])]);
        });
    }

    public function remove(Business $business, BusinessUser $m, User $actor): void
    {
        if ($business->owner_user_id === $m->user_id) {
            throw ValidationException::withMessages(['user' => 'The owner cannot be removed. Transfer ownership first.']);
        }
        if ($m->user_id === $actor->id) {
            throw ValidationException::withMessages(['user' => 'You cannot remove yourself.']);
        }
        DB::transaction(function () use ($business, $m, $actor) {
            app(ConversationService::class)->reassignUserConversationsToBot($m->user_id, $actor);
            TeamUser::where('user_id', $m->user_id)->whereIn('team_id', Team::pluck('id'))->delete();
            DB::table('personal_access_tokens')->where('tokenable_id', $m->user_id)->where('business_id', $business->id)->delete();
            $m->delete();
        });
    }

    public function logoutSessions(Business $business, string $userId): int
    {
        return DB::table('personal_access_tokens')->where('tokenable_id', $userId)->where('business_id', $business->id)->delete();
    }

    /** Sets a new temporary password and emails it. Only for users who belong to this business alone. */
    public function resetPassword(Business $business, BusinessUser $m): void
    {
        $others = BusinessUser::where('user_id', $m->user_id)->where('business_id', '!=', $business->id)->exists();
        if ($others) {
            throw ValidationException::withMessages(['user' => 'This user belongs to other businesses too; they must reset their own password.']);
        }
        if ($business->owner_user_id === $m->user_id) {
            throw ValidationException::withMessages(['user' => 'The owner must reset their own password.']);
        }
        $password = Str::password(12, symbols: false);
        $user = $m->user;
        $user->forceFill(['password' => $password, 'tokens_invalidated_at' => now()])->save();
        $user->tokens()->delete();
        try {
            Mail::to($user->email)->send(new InvitationMail(
                config('app.name').' — your password was reset',
                'Your password was reset',
                "An administrator of {$business->name} reset your password.\n\nTemporary password: {$password}\n\nSign in and change it from your profile.",
                rtrim((string) config('services.frontend_url'), '/').'/signin',
                'Sign in',
            ));
        } catch (\Throwable $e) {
            Log::error('Password reset mail failed', ['user' => $user->id, 'error' => $e->getMessage()]);
            throw ValidationException::withMessages(['user' => 'The password was reset but the email could not be sent. Try again.']);
        }
    }

    /**
     * Throws 403 PLAN_LIMIT_REACHED (or 402 SUBSCRIPTION_REQUIRED for a lapsed account) when
     * `$adding` more seats would exceed the plan's `seats_included`. `$adding = 0` re-validates a
     * seat already counted (accepting a pending invitation after the plan shrank).
     */
    public function enforceSeats(Business $business, int $adding = 1): void
    {
        app(EntitlementService::class)->enforceLimit($business->id, 'seats_included', $adding,
            "You've reached your plan's user limit ({limit}). Upgrade to add more team members.");
    }

    public function cleanRoles(array $roles): array
    {
        $roles = array_values(array_unique(array_filter($roles, 'is_string')));
        $allowed = array_values(array_diff(Role::values(), [Role::Owner->value]));
        $bad = array_diff($roles, $allowed);
        if ($bad || ! $roles) {
            throw ValidationException::withMessages(['roles' => 'Choose at least one valid role (owner cannot be assigned).']);
        }

        return $roles;
    }

    private function sendInvitationMail(Business $business, BusinessUser $m, User $inviter, bool $direct): void
    {
        try {
            if ($direct) {
                Mail::to($m->user->email)->send(new InvitationMail(
                    "You were added to {$business->name}",
                    "Welcome to {$business->name}",
                    "{$inviter->name} added you to {$business->name} on ".config('app.name').'. Sign in with the password they shared with you.',
                    rtrim((string) config('services.frontend_url'), '/').'/signin',
                    'Sign in',
                ));

                return;
            }
            Mail::to($m->user->email)->send(new InvitationMail(
                "{$inviter->name} invited you to {$business->name}",
                "Join {$business->name}",
                "{$inviter->name} invited you to join {$business->name} on ".config('app.name').' as '.implode(', ', array_map(fn ($r) => str_replace('_', ' ', $r), $m->roles ?? []))
                    .".\n\nThis invitation expires in ".self::INVITATION_DAYS.' days.',
                $this->invitationUrl((string) $m->invitation_token),
                'Accept invitation',
            ));
        } catch (\Throwable $e) {
            Log::error('Invitation mail failed', ['membership' => $m->id, 'error' => $e->getMessage()]);
        }
    }
}
