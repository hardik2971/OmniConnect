<?php

namespace App\Services\Connectors;

use App\Models\Contact;
use App\Models\HubspotContactLink;
use App\Models\MessageTemplate;
use App\Services\Inbox\ConversationService;
use App\Services\Inbox\OutboundMessageService;
use App\Support\Tenant;

/**
 * HubSpot workflow custom action "Send WhatsApp template": resolves the business (portal id),
 * the synced contact (link table) and the named template, then sends it into the inbox.
 */
class HubspotWorkflowService
{
    public function __construct(private HubspotService $oauth) {}

    /** @return array{ok: bool, message: string} */
    public function sendWhatsappTemplate(array $body): array
    {
        $portalId = $body['origin']['portalId'] ?? null;
        $objectId = $body['object']['objectId'] ?? null;
        $input = (array) ($body['inputFields'] ?? $body['fields'] ?? []);
        $templateName = trim((string) ($input['templateName'] ?? ''));
        $language = trim((string) ($input['language'] ?? ''));
        $app = config('app.name', 'OmniConnect');

        if (! $portalId || $objectId === null) {
            return ['ok' => false, 'message' => 'Missing portal or object id.'];
        }
        if ($templateName === '') {
            return ['ok' => false, 'message' => 'No template name provided.'];
        }
        $businessId = $this->oauth->businessIdForHub($portalId);
        if (! $businessId) {
            return ['ok' => false, 'message' => "No {$app} business is connected to this HubSpot portal."];
        }

        return Tenant::run($businessId, function () use ($objectId, $templateName, $language, $app) {
            $link = HubspotContactLink::query()->where('hubspot_contact_id', (string) $objectId)->first();
            $contact = $link ? Contact::query()->find($link->contact_id) : null;
            if (! $contact) {
                return ['ok' => false, 'message' => "This contact is not synced to {$app}."];
            }
            $template = MessageTemplate::query()->where('name', $templateName)
                ->when($language !== '', fn ($q) => $q->where('language', $language))
                ->orderByRaw("CASE WHEN status = 'APPROVED' THEN 0 ELSE 1 END")->first();
            if (! $template) {
                return ['ok' => false, 'message' => "WhatsApp template \"{$templateName}\" not found."];
            }

            $conversation = app(ConversationService::class)->findOrCreateForContact($contact);
            $message = app(OutboundMessageService::class)->sendTemplate($conversation, $template, [], null, 'api');

            return $message->status === 'failed'
                ? ['ok' => false, 'message' => 'Failed to send the WhatsApp template.']
                : ['ok' => true, 'message' => 'WhatsApp template sent.'];
        });
    }
}
