<?php

namespace App\Services\Campaigns;

use App\Models\MessageTemplate;
use App\Models\TrackedLink;
use App\Models\TrackedLinkClick;
use App\Support\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Branded click-tracking links for template URL buttons (port of tracked-link.service).
 * `applyClickTracking()` rewrites static URL buttons to `{app.url}/api/v1/r/{code}` before a
 * template is submitted to Meta (the template-submission code calls it when click_tracking_enabled);
 * `resolveClick()` backs the public redirect and logs human clicks.
 */
class TrackedLinkService
{
    /** Link-preview crawlers, bots and scripting clients — redirected but never counted. */
    private const NON_HUMAN_UA = '/(facebookexternalhit|telegrambot|twitterbot|linkedinbot|slackbot|discordbot|pinterestbot|redditbot|googlebot|bingbot|yandexbot|applebot|bot\b|crawler|spider|scraper|curl|wget|python-requests|axios|node-fetch|go-http-client|okhttp|headlesschrome|phantomjs)/i';

    public function baseUrl(): string
    {
        return rtrim((string) config('app.url'), '/').'/api/v1/r';
    }

    public function urlFor(TrackedLink $link): string
    {
        return $this->baseUrl().'/'.$link->short_code;
    }

    /**
     * Rewrite a template's static URL buttons to tracking links, upserting one tracked_link per
     * (template, button position). Idempotent: an already-branded URL is reused, never double-wrapped.
     * Dynamic URL buttons ({{n}}) are left alone. Returns the rewritten components.
     */
    public function applyClickTracking(MessageTemplate $template, array $components): array
    {
        foreach ($components as &$component) {
            if (strtoupper((string) ($component['type'] ?? '')) !== 'BUTTONS' || ! is_array($component['buttons'] ?? null)) {
                continue;
            }
            foreach ($component['buttons'] as $i => &$button) {
                if (strtoupper((string) ($button['type'] ?? '')) !== 'URL' || ! is_string($button['url'] ?? null)) {
                    continue;
                }
                $url = $button['url'];
                if (str_contains($url, '{{')) {
                    continue;
                }
                if (($code = $this->extractCode($url)) && ($byCode = TrackedLink::query()->withoutGlobalScope('business')->where('short_code', $code)->first())) {
                    $button['url'] = $this->urlFor($byCode);

                    continue;
                }
                $link = TrackedLink::query()->withoutGlobalScope('business')
                    ->where('message_template_id', $template->id)->where('button_index', $i)->first();
                if ($link) {
                    if ($link->destination_url !== $url) {
                        $link->update(['destination_url' => $url]);
                    }
                } else {
                    $link = new TrackedLink([
                        'message_template_id' => $template->id,
                        'button_index' => $i,
                        'short_code' => $this->newCode(),
                        'destination_url' => $url,
                    ]);
                    $link->business_id = $template->business_id ?? Tenant::id();
                    $link->save();
                }
                $button['url'] = $this->urlFor($link);
            }
            unset($button);
        }
        unset($component);

        return $components;
    }

    /**
     * Resolve a short code to its destination and record the click (humans only).
     * Returns null when the code is unknown.
     */
    public function resolveClick(string $code, ?string $userAgent = null, ?string $ip = null): ?string
    {
        $link = TrackedLink::query()->withoutGlobalScope('business')->where('short_code', $code)->first();
        if (! $link) {
            return null;
        }

        if (! $this->isNonHuman($userAgent)) {
            try {
                Tenant::run($link->business_id, function () use ($link, $userAgent, $ip) {
                    $now = now();
                    TrackedLinkClick::create([
                        'tracked_link_id' => $link->id,
                        'clicked_at' => $now,
                        'ip' => $ip,
                        'user_agent' => $userAgent ? Str::limit($userAgent, 500, '') : null,
                    ]);
                    TrackedLink::query()->whereKey($link->id)->update([
                        'click_count' => DB::raw('click_count + 1'),
                        'last_clicked_at' => $now,
                    ]);
                });
            } catch (\Throwable $e) {
                Log::warning('[tracked-link] failed to record click', ['code' => $code, 'error' => $e->getMessage()]);
            }
        }

        return $link->destination_url;
    }

    public function isNonHuman(?string $userAgent): bool
    {
        return $userAgent === null || trim($userAgent) === '' || preg_match(self::NON_HUMAN_UA, $userAgent) === 1;
    }

    private function extractCode(string $url): ?string
    {
        return preg_match('#/r/([A-Za-z0-9]+)/?$#', $url, $m) ? $m[1] : null;
    }

    private function newCode(): string
    {
        do {
            $code = substr(str_replace('-', '', (string) Str::uuid()), 0, 10);
        } while (TrackedLink::query()->withoutGlobalScope('business')->where('short_code', $code)->exists());

        return $code;
    }
}
