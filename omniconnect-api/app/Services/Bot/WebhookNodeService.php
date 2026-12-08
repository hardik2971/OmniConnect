<?php

namespace App\Services\Bot;

/**
 * Runs a webhook node's *unsaved* configuration server-side (a browser can't reach an
 * arbitrary third-party endpoint because of CORS) and reports what came back.
 */
class WebhookNodeService
{
    public function test(array $input): array
    {
        $startedAt = microtime(true);
        $result = WebhookRequestBuilder::execute([
            'url' => $input['url'],
            'method' => $input['method'] ?? '',
            'headers' => $input['headers'] ?? null,
            'query_params' => $input['query_params'] ?? null,
            'body_type' => $input['body_type'] ?? null,
            'body_template' => $input['body_template'] ?? null,
            'body_content_type' => $input['body_content_type'] ?? null,
            'body_params' => $input['body_params'] ?? null,
            'variables' => $input['variables'] ?? [],
        ]);
        $text = $result['response_text'];

        $resolved = [];
        foreach ($input['response_variables'] ?? [] as $rv) {
            $name = WebhookRequestBuilder::normalizeVariableName((string) ($rv['variableName'] ?? ''));
            if ($name === '') {
                continue;
            }
            if (WebhookRequestBuilder::isListMapping($rv)) {
                $options = WebhookRequestBuilder::extractOptionPairs($text, $rv);
                $resolved[] = ['name' => $name, 'value' => json_encode($options, JSON_UNESCAPED_UNICODE), 'target_type' => 'variable', 'kind' => 'list', 'options' => $options];
            } else {
                $resolved[] = [
                    'name' => $name,
                    'value' => WebhookRequestBuilder::extractValue($text, (string) ($rv['responsePath'] ?? '')),
                    'target_type' => WebhookRequestBuilder::inferTargetType((string) ($rv['variableName'] ?? ''), $rv['targetType'] ?? null),
                    'kind' => 'value',
                ];
            }
        }

        $response = $result['response'];

        return [
            'request' => ['url' => $result['url'], 'method' => $result['method'], 'headers' => $result['headers'], 'body_type' => $result['body_type']],
            'status' => $response->status(),
            'status_text' => $response->reason(),
            'headers' => collect($response->headers())->map(fn ($v) => is_array($v) ? implode(', ', $v) : $v)->all(),
            'body' => $text,
            'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
            'resolved_variables' => $resolved,
        ];
    }
}
