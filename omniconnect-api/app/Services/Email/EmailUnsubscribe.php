<?php

namespace App\Services\Email;

use App\Models\Business;
use App\Models\Contact;
use App\Support\Tenant;
use Illuminate\Support\Facades\Log;

/**
 * Unsubscribing from campaign mail. Every campaign email carries a link and List-Unsubscribe headers (RFC 2369, and
 * RFC 8058 one-click) holding a token signed with the app key: "{business id}.{contact id}.{signature}".
 * Unsubscribing turns off the contact's "allow campaigns" (allow_campaign), the same opt-out the contact page, STOP
 * replies and the chatbot's unsubscribe step use, so no campaign reaches them again until the team turns it back on.
 */
class EmailUnsubscribe
{
    public static function token(string $businessId, string $contactId): string
    {
        return $businessId.'.'.$contactId.'.'.self::sign($businessId, $contactId);
    }

    /** Where mail programs post the one-click unsubscribe (List-Unsubscribe header). */
    public static function oneClickUrl(string $businessId, string $contactId): string
    {
        return rtrim((string) config('app.url'), '/').'/api/v1/email/unsubscribe?token='.rawurlencode(self::token($businessId, $contactId));
    }

    /** The page the link in the mail opens: it asks before unsubscribing, so link scanners don't unsubscribe anyone. */
    public static function pageUrl(string $businessId, string $contactId): string
    {
        $base = rtrim((string) (config('services.frontend_url') ?: config('app.url')), '/');

        return $base.'/unsubscribe?token='.rawurlencode(self::token($businessId, $contactId));
    }

    /**
     * The contact a token names, with its business, or null when the token is not one of ours.
     *
     * @return array{business: Business, contact: Contact}|null
     */
    public function resolve(string $token): ?array
    {
        $parts = explode('.', trim($token));
        if (count($parts) !== 3 || ! hash_equals(self::sign($parts[0], $parts[1]), $parts[2])) {
            return null;
        }
        $business = Business::query()->find($parts[0]);
        if (! $business) {
            return null;
        }
        $contact = Tenant::run($business->id, fn () => Contact::query()->find($parts[1]));

        return $contact ? ['business' => $business, 'contact' => $contact] : null;
    }

    /** @return array{business_name: string, unsubscribed: bool}|null */
    public function status(string $token): ?array
    {
        $found = $this->resolve($token);

        return $found ? ['business_name' => (string) $found['business']->name, 'unsubscribed' => ! $found['contact']->allow_campaign] : null;
    }

    /** @return array{business_name: string, unsubscribed: bool}|null */
    public function unsubscribe(string $token): ?array
    {
        $found = $this->resolve($token);
        if (! $found) {
            return null;
        }
        $contact = $found['contact'];
        if ($contact->allow_campaign) {
            Tenant::run($found['business']->id, fn () => $contact->forceFill(['allow_campaign' => false])->save());
            Log::info('A contact unsubscribed from campaign mail', ['business_id' => $found['business']->id, 'contact_id' => $contact->id]);
        }

        return ['business_name' => (string) $found['business']->name, 'unsubscribed' => true];
    }

    private static function sign(string $businessId, string $contactId): string
    {
        return substr(hash_hmac('sha256', 'email-unsubscribe|'.$businessId.'|'.$contactId, (string) config('app.key')), 0, 40);
    }
}
