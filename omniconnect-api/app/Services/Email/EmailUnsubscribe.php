<?php

namespace App\Services\Email;

use App\Models\Business;
use App\Models\Contact;
use App\Support\Tenant;
use Illuminate\Support\Facades\Log;

/**
 * Unsubscribing from campaign mail. Every campaign email carries a link and List-Unsubscribe headers (RFC 2369, and
 * RFC 8058 one-click) holding a token signed with the app key: "{business id}.{contact id}.{signature}".
 * Unsubscribing stops campaign mail only (contacts.email_opted_out): campaigns pass over the email channel for them and
 * go on to their next channel, if any. The "allow campaigns" switch (allow_campaign, every channel; the contact page,
 * STOP replies and the chatbot's unsubscribe step) is left as it is. The team can turn mail back on on the contact page.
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

        return $found ? ['business_name' => (string) $found['business']->name, 'unsubscribed' => (bool) $found['contact']->email_opted_out] : null;
    }

    /** @return array{business_name: string, unsubscribed: bool}|null */
    public function unsubscribe(string $token): ?array
    {
        $found = $this->resolve($token);
        if (! $found) {
            return null;
        }
        $contact = $found['contact'];
        if (! $contact->email_opted_out) {
            Tenant::run($found['business']->id, fn () => $contact->forceFill(['email_opted_out' => true, 'email_opted_out_at' => now()])->save());
            Log::info('A contact unsubscribed from campaign mail', ['business_id' => $found['business']->id, 'contact_id' => $contact->id]);
        }

        return ['business_name' => (string) $found['business']->name, 'unsubscribed' => true];
    }

    private static function sign(string $businessId, string $contactId): string
    {
        return substr(hash_hmac('sha256', 'email-unsubscribe|'.$businessId.'|'.$contactId, (string) config('app.key')), 0, 40);
    }
}
