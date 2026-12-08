<?php

namespace App\Services\Bot;

use App\Models\Contact;

/** Bot copy rendering: `@variable` → session variables, `{{attribute}}` → contact attributes. */
class BotText
{
    /** Built-in contact fields + custom attributes keyed by attribute name. */
    public static function contactAttributes(?Contact $contact): array
    {
        if (! $contact) {
            return [];
        }
        $fullName = (string) ($contact->name ?? '');
        $parts = preg_split('/\s+/', trim($fullName), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        $map = [
            'name' => $fullName,
            'fullname' => $fullName,
            'firstname' => $parts[0] ?? '',
            'lastname' => count($parts) > 1 ? implode(' ', array_slice($parts, 1)) : '',
            'phone' => (string) ($contact->phone ?? ''),
            'country_code' => (string) ($contact->country_code ?? ''),
            'email' => (string) ($contact->email ?? ''),
        ];
        foreach ((array) ($contact->attributes ?? []) as $key => $value) {
            if ($key !== '' && $key !== null) {
                $map[(string) $key] = is_scalar($value) || $value === null ? (string) $value : json_encode($value);
            }
        }

        return $map;
    }

    public static function render(string $template, array $sessionVariables, array $contactAttributes): string
    {
        $result = WebhookRequestBuilder::replaceSessionTokens($template,
            fn ($key) => WebhookRequestBuilder::resolveCi($sessionVariables, $key) ?? '');

        return preg_replace_callback('/\{\{([^}]+)\}\}/', function ($m) use ($sessionVariables, $contactAttributes) {
            $key = trim($m[1]);
            if ($key === 'user_name' || $key === 'patient_name') {
                return WebhookRequestBuilder::resolveCi($contactAttributes, $key)
                    ?? ($contactAttributes['name'] ?? null)
                    ?? WebhookRequestBuilder::resolveCi($sessionVariables, $key)
                    ?? ($sessionVariables['name'] ?? null)
                    ?? '';
            }

            return WebhookRequestBuilder::resolveCi($contactAttributes, $key)
                ?? WebhookRequestBuilder::resolveCi($sessionVariables, $key)
                ?? '';
        }, $result) ?? $result;
    }
}
