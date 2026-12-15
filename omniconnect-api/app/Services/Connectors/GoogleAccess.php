<?php

namespace App\Services\Connectors;

use App\Models\ConnectedAccount;
use App\Models\GoogleConnection;
use Illuminate\Support\Facades\Http;

/** Sheets and Calendar are separate connections, but to Google they are one permission for our whole app. */
class GoogleAccess
{
    /**
     * Gives back the access of a connection that was just deleted. Google then ends every sign-in this person has with us,
     * so it is only done when no other connection of theirs is left.
     */
    public static function release(?string $email, ?string $token): void
    {
        $inUse = ! $email
            || GoogleConnection::withoutGlobalScopes()->where('google_email', $email)->exists()
            || ConnectedAccount::withoutGlobalScopes()->where('provider', OAuthAccountService::GOOGLE_CALENDAR)->where('external_id', $email)->exists();
        if (! $inUse && $token) {
            rescue(fn () => Http::asForm()->timeout(10)->post('https://oauth2.googleapis.com/revoke', ['token' => $token]), report: false);
        }
    }
}
