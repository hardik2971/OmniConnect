<?php

/*
| Test-only stand-ins for classes owned by the "messaging core" half of the API.
| Each class is declared ONLY when the real one does not exist yet, so these stubs
| disappear automatically once the core half is merged. Never referenced from app/.
*/

namespace App\Exceptions {
    if (! class_exists(WhatsAppException::class)) {
        class WhatsAppException extends \RuntimeException
        {
        }
    }
}

namespace App\Events\Domain {
    if (! class_exists(InboundMessageReceived::class)) {
        class InboundMessageReceived
        {
            use \Illuminate\Foundation\Events\Dispatchable;

            public function __construct(public \App\Models\Message $message) {}
        }
    }
    if (! class_exists(MessageStatusUpdated::class)) {
        class MessageStatusUpdated
        {
            use \Illuminate\Foundation\Events\Dispatchable;

            public function __construct(public \App\Models\Message $message, public string $status) {}
        }
    }
    if (! class_exists(ConversationAssigned::class)) {
        class ConversationAssigned
        {
            use \Illuminate\Foundation\Events\Dispatchable;

            public function __construct(public \App\Models\Conversation $conversation) {}
        }
    }
    if (! class_exists(ContactCreated::class)) {
        class ContactCreated
        {
            use \Illuminate\Foundation\Events\Dispatchable;

            public function __construct(public \App\Models\Contact $contact) {}
        }
    }
}

namespace App\Services\WhatsApp {
    if (! class_exists(WhatsAppCloudService::class)) {
        class WhatsAppCloudService
        {
            public function sendText(\App\Models\Business $b, string $to, string $body, ?string $replyToWamid = null): array
            {
                return ['wamid' => null, 'response' => []];
            }

            public function sendTemplate(\App\Models\Business $b, string $to, string $name, string $language, array $components = []): array
            {
                return ['wamid' => null, 'response' => []];
            }

            public function sendMedia(\App\Models\Business $b, string $to, string $type, string $linkOrMediaId, ?string $caption = null, ?string $filename = null): array
            {
                return ['wamid' => null, 'response' => []];
            }

            public function sendInteractive(\App\Models\Business $b, string $to, array $interactive): array
            {
                return ['wamid' => null, 'response' => []];
            }

            public function graph(\App\Models\Business $b, string $method, string $path, array $payload = []): array
            {
                return ['wamid' => null, 'response' => []];
            }
        }
    }
}

namespace App\Services\Inbox {
    if (! class_exists(ConversationService::class)) {
        class ConversationService
        {
            public function findOrCreateForContact(\App\Models\Contact $contact): \App\Models\Conversation
            {
                return \App\Models\Conversation::firstOrCreate(
                    ['business_id' => $contact->business_id, 'contact_id' => $contact->id, 'channel' => 'whatsapp'],
                    ['status' => 'open']
                );
            }
        }
    }
    if (! class_exists(OutboundMessageService::class)) {
        class OutboundMessageService
        {
            public function sendText(\App\Models\Conversation $c, string $body, ?\App\Models\User $sender, string $senderType = 'user', array $extra = []): \App\Models\Message
            {
                return \App\Models\Message::create(['business_id' => $c->business_id, 'conversation_id' => $c->id, 'direction' => 'outbound', 'type' => 'text', 'text' => $body, 'sender_id' => $sender?->id, 'sender_type' => $senderType, 'status' => 'sent']);
            }

            public function sendTemplate(\App\Models\Conversation $c, \App\Models\MessageTemplate $t, array $components, ?\App\Models\User $sender, string $senderType = 'user'): \App\Models\Message
            {
                return \App\Models\Message::create(['business_id' => $c->business_id, 'conversation_id' => $c->id, 'direction' => 'outbound', 'type' => 'template', 'template_id' => $t->id, 'payload' => ['components' => $components], 'sender_id' => $sender?->id, 'sender_type' => $senderType, 'status' => 'sent']);
            }

            public function sendInteractive(\App\Models\Conversation $c, array $interactive, ?\App\Models\User $sender, string $senderType = 'bot'): \App\Models\Message
            {
                return \App\Models\Message::create(['business_id' => $c->business_id, 'conversation_id' => $c->id, 'direction' => 'outbound', 'type' => 'interactive', 'payload' => $interactive, 'sender_id' => $sender?->id, 'sender_type' => $senderType, 'status' => 'sent']);
            }
        }
    }
}

namespace App\Services\AI {
    if (! class_exists(ClaudeClient::class)) {
        class ClaudeClient
        {
            public function complete(string $system, array $messages, int $maxTokens = 1024, ?float $temperature = null): string
            {
                return '';
            }
        }
    }
}

namespace App\Services\Notifications {
    if (! class_exists(NotificationService::class)) {
        class NotificationService
        {
            public function notify(string $businessId, array|string $userIds, string $type, string $title, ?string $body = null, array $data = [])
            {
                return null;
            }
        }
    }
}
