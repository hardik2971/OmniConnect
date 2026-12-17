<?php

namespace App\Services\AI;

use Illuminate\Support\Facades\Log;

/**
 * AI campaign copywriter (reference: ai-copywriter.service): Meta-compliant WhatsApp template
 * copy from a brief, and policy compliance checks — on Claude via ClaudeClient.
 */
class AiCopywriterService
{
    public const MAX_BODY_CHARS = 1024;

    public const MAX_INPUT_CHARS = 4000;

    public const MAX_FOOTER_CHARS = 60;

    public const MAX_COMPLIANCE_ISSUES = 6;

    public const DEFAULT_LANGUAGE = 'en_US';

    public const CATEGORIES = ['MARKETING', 'UTILITY', 'AUTHENTICATION'];

    public const TONES = ['friendly', 'professional', 'urgent', 'playful'];

    public const SEVERITIES = ['high', 'medium', 'low'];

    public const COPY_SYSTEM_PROMPT = <<<'TXT'
You are an expert WhatsApp marketing copywriter for a business-messaging platform.
Write a high-converting WhatsApp broadcast TEMPLATE message that fully complies with Meta's WhatsApp Business Messaging Policy and template guidelines.
Respond with ONLY a JSON object — no markdown, no code fences, no commentary — matching exactly:
{"body": string, "footer": string}
Rules:
- "body": the message text, at most 1024 characters. Friendly, clear, and persuasive with a single clear call to action.
- Use WhatsApp formatting sparingly (*bold*, _italic_) and at most one personalization placeholder written as {{name}}. NEVER start or end the body with a placeholder.
- "footer": a short optional footer (<=60 chars), e.g. an opt-out line like "Reply STOP to unsubscribe". Empty string if not needed.
- Do NOT include any content that violates Meta policy: no adult, gambling, illegal, tobacco/drugs, hateful, deceptive, or misleading content; no false urgency or unverifiable claims.
- Do NOT invent prices, discounts, or facts that were not given in the brief.
TXT;

    public const COMPLIANCE_SYSTEM_PROMPT = <<<'TXT'
You are a Meta WhatsApp policy compliance reviewer.
Evaluate a WhatsApp message TEMPLATE body against Meta's WhatsApp Business Messaging Policy and template content guidelines.
Respond with ONLY a JSON object — no markdown, no code fences, no commentary — matching exactly:
{"compliant": boolean, "issues": [{"severity": "high" | "medium" | "low", "message": string}]}
Flag a violation when the content includes any of: prohibited goods/services (adult content, illegal products, drugs/tobacco, weapons, gambling where restricted), hateful/harassing/violent/discriminatory language, deceptive or misleading claims, false urgency or guaranteed outcomes, requests for sensitive personal/financial data (full card numbers, passwords, OTP harvesting), MLM/pyramid schemes, or content that is abusive, threatening, or spammy.
Also flag formatting/policy problems: body that starts or ends with a {{variable}}, body longer than 1024 characters, or all-caps shouting.
Rules:
- "message" must be a short, specific, human-readable explanation of the problem and how to fix it.
- "severity": "high" for clear policy violations likely to cause rejection/ban, "medium" for risky content, "low" for minor style/best-practice issues.
- If the content is fully compliant, return {"compliant": true, "issues": []}.
- Judge ONLY the provided text. Do not invent issues that are not present.
TXT;

    public static function isConfigured(): bool
    {
        return app(ClaudeClient::class)->for('copywriter')->isConfigured();
    }

    /** @return array{available: true, body: string, footer: string} */
    public function generateCampaignCopy(string $brief, ?string $category = null, ?string $tone = null, ?string $language = null): array
    {
        $brief = mb_substr(trim($brief), 0, self::MAX_INPUT_CHARS);
        $category = $category ?: 'MARKETING';
        $tone = $tone ?: 'friendly';
        $language = $language ?: self::DEFAULT_LANGUAGE;

        $prompt = "Campaign brief: {$brief}\nTemplate category: {$category}\nTone: {$tone}\nLanguage code: {$language} (write the copy in this language).";
        $raw = app(ClaudeClient::class)->for('copywriter')->complete(self::COPY_SYSTEM_PROMPT, [['role' => 'user', 'content' => $prompt]], 800);
        $obj = AiJson::parseObject($raw);

        $body = is_string($obj['body'] ?? null) ? trim($obj['body']) : '';
        if ($body === '') {
            $body = trim($raw); // last-resort fallback
        }
        $body = mb_substr($body, 0, self::MAX_BODY_CHARS);
        $footer = is_string($obj['footer'] ?? null) ? mb_substr(trim($obj['footer']), 0, self::MAX_FOOTER_CHARS) : '';

        Log::info('[AiCopywriter] Generated campaign copy', ['category' => $category, 'tone' => $tone, 'length' => mb_strlen($body)]);

        return ['available' => true, 'body' => $body, 'footer' => $footer];
    }

    /** @return array{available: true, compliant: bool, issues: array<int, array{severity: string, message: string}>} */
    public function checkCompliance(string $body, ?string $category = null): array
    {
        $text = mb_substr(trim($body), 0, self::MAX_INPUT_CHARS);
        if ($text === '') {
            return ['available' => true, 'compliant' => true, 'issues' => []];
        }
        $category = $category ?: 'MARKETING';
        $raw = app(ClaudeClient::class)->for('copywriter')->complete(
            self::COMPLIANCE_SYSTEM_PROMPT,
            [['role' => 'user', 'content' => "Template category: {$category}\n\nTemplate body:\n\"\"\"\n{$text}\n\"\"\""]],
            700,
        );
        $obj = AiJson::parseObject($raw);

        $issues = collect(is_array($obj['issues'] ?? null) ? $obj['issues'] : [])
            ->map(function ($i) {
                $message = is_array($i) && is_string($i['message'] ?? null) ? trim($i['message']) : '';
                if ($message === '') {
                    return null;
                }
                $sev = strtolower((string) ($i['severity'] ?? ''));

                return ['severity' => in_array($sev, self::SEVERITIES, true) ? $sev : 'medium', 'message' => $message];
            })
            ->filter()
            ->take(self::MAX_COMPLIANCE_ISSUES)
            ->values()
            ->all();

        return ['available' => true, 'compliant' => count($issues) === 0, 'issues' => $issues];
    }
}
