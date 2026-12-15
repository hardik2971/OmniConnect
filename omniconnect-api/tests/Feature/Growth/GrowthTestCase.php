<?php

namespace Tests\Feature\Growth;

require_once __DIR__.'/Support/CoreStubs.php';

use App\Models\Business;
use App\Models\BusinessUser;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\MessageTemplate;
use App\Models\User;
use App\Services\AI\ClaudeClient;
use App\Services\Inbox\ConversationService;
use App\Services\Inbox\OutboundMessageService;
use App\Services\Notifications\NotificationService;
use App\Services\WhatsApp\WhatsAppCloudService;
use App\Support\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Base for growth-half feature tests: tenant + token helpers and recording fakes for the
 * messaging-core services (works whether the real core classes exist or only the stubs).
 */
abstract class GrowthTestCase extends TestCase
{
    use RefreshDatabase;

    /** Every outbound call recorded by the fakes: [method, args...]. */
    public static array $sent = [];

    /** Next string returned by the fake ClaudeClient. */
    public static string $claudeReply = '';

    /** Canned Graph bodies for the fake WhatsAppCloudService::graph(), keyed by path (the real graph() returns the decoded body). */
    public static array $graphResponses = [];

    protected Business $business;

    protected User $user;

    protected string $token;

    protected function setUp(): void
    {
        parent::setUp();
        Tenant::set(null);
        self::$sent = [];
        self::$claudeReply = '';
        self::$graphResponses = [];
        $this->fakeCore();
    }

    protected function tearDown(): void
    {
        Tenant::set(null);
        parent::tearDown();
    }

    /** Creates a business with a connected channel, a member with $roles, and a Sanctum token bound to it. */
    protected function createTenant(array $roles = ['owner'], array $businessAttrs = []): array
    {
        $user = User::create(['name' => 'Test User', 'email' => uniqid('u').'@example.com', 'password' => 'Password123', 'is_email_verified' => true]);
        $business = Business::create(array_merge([
            'name' => 'Test Biz', 'owner_user_id' => $user->id, 'channel_status' => 'connected',
            'phone_number_id' => '1234567890', 'waba_id' => '9876543210', 'access_token' => 'test-token',
            'phone_number' => '919999999999', 'timezone' => 'Asia/Kolkata',
        ], $businessAttrs));
        BusinessUser::create(['business_id' => $business->id, 'user_id' => $user->id, 'roles' => $roles, 'accepted_at' => now()]);
        $user->update(['current_business_id' => $business->id]);
        $plain = $user->createToken('test');
        $plain->accessToken->forceFill(['business_id' => $business->id])->save();

        $this->business = $business;
        $this->user = $user;
        $this->token = $plain->plainTextToken;

        return [$user, $business, $plain->plainTextToken];
    }

    protected function authHeaders(?string $token = null): array
    {
        return ['Authorization' => 'Bearer '.($token ?? $this->token), 'Accept' => 'application/json'];
    }

    /** Run tenant-scoped setup code (factories etc.) inside the current business. */
    protected function inTenant(callable $fn): mixed
    {
        return Tenant::run($this->business->id, $fn);
    }

    protected function makeContact(string $waId = '919800000001', array $attrs = []): Contact
    {
        return $this->inTenant(fn () => Contact::create(array_merge([
            'name' => 'Contact '.$waId, 'country_code' => '91', 'phone' => substr($waId, 2), 'wa_id' => $waId,
        ], $attrs)));
    }

    protected function makeTemplate(string $name = 'promo', array $attrs = []): MessageTemplate
    {
        return $this->inTenant(fn () => MessageTemplate::create(array_merge([
            'name' => $name, 'language' => 'en', 'category' => 'MARKETING', 'status' => 'APPROVED',
            'components' => [['type' => 'BODY', 'text' => 'Hello {{1}}']],
        ], $attrs)));
    }

    /** Persists an inbound message (does not dispatch any event). */
    protected function makeInbound(Contact $contact, string $text): Message
    {
        return $this->inTenant(function () use ($contact, $text) {
            $conversation = Conversation::firstOrCreate(
                ['contact_id' => $contact->id, 'channel' => 'whatsapp'],
                ['status' => 'open', 'last_inbound_at' => now(), 'window_expires_at' => now()->addDay()]
            );

            return Message::create([
                'conversation_id' => $conversation->id, 'wamid' => 'wamid.in.'.uniqid(), 'direction' => 'inbound',
                'type' => 'text', 'text' => $text, 'sender_type' => 'contact', 'status' => 'received',
            ]);
        });
    }

    /** Binds recording fakes for every core service (subclasses, so type-hints still pass). */
    protected function fakeCore(): void
    {
        $this->app->instance(WhatsAppCloudService::class, new class extends WhatsAppCloudService
        {
            public function __construct() {}

            public function sendText(\App\Models\Business $b, string $to, string $body, ?string $replyToWamid = null): array
            {
                GrowthTestCase::$sent[] = ['wa.sendText', $to, $body];

                return ['wamid' => 'wamid.'.uniqid(), 'response' => []];
            }

            public function sendTemplate(\App\Models\Business $b, string $to, string $name, string $language, array $components = []): array
            {
                GrowthTestCase::$sent[] = ['wa.sendTemplate', $to, $name, $language, $components];

                return ['wamid' => 'wamid.'.uniqid(), 'response' => []];
            }

            public function sendMedia(\App\Models\Business $b, string $to, string $type, string $linkOrMediaId, ?string $caption = null, ?string $filename = null): array
            {
                GrowthTestCase::$sent[] = ['wa.sendMedia', $to, $type, $linkOrMediaId, $caption];

                return ['wamid' => 'wamid.'.uniqid(), 'response' => []];
            }

            public function sendInteractive(\App\Models\Business $b, string $to, array $interactive): array
            {
                GrowthTestCase::$sent[] = ['wa.sendInteractive', $to, $interactive];

                return ['wamid' => 'wamid.'.uniqid(), 'response' => []];
            }

            public function graph(\App\Models\Business $b, string $method, string $path, array $payload = []): array
            {
                GrowthTestCase::$sent[] = ['wa.graph', $method, $path, $payload];

                return GrowthTestCase::$graphResponses[$path] ?? [];
            }
        });

        $this->app->instance(ConversationService::class, new class extends ConversationService
        {
            public function __construct() {}

            public function findOrCreateForContact(\App\Models\Contact $contact): \App\Models\Conversation
            {
                $existing = \App\Models\Conversation::withoutGlobalScopes()->where('business_id', $contact->business_id)
                    ->where('contact_id', $contact->id)->where('channel', 'whatsapp')->first();
                if ($existing) {
                    return $existing;
                }
                $c = new \App\Models\Conversation(['contact_id' => $contact->id, 'channel' => 'whatsapp', 'status' => 'open']);
                $c->business_id = $contact->business_id;
                $c->save();

                return $c;
            }
        });

        $this->app->instance(OutboundMessageService::class, new class extends OutboundMessageService
        {
            public function __construct() {}

            private function store(\App\Models\Conversation $c, array $attrs): \App\Models\Message
            {
                $m = new \App\Models\Message(array_merge([
                    'conversation_id' => $c->id, 'direction' => 'outbound', 'status' => 'sent',
                    'wamid' => 'wamid.'.uniqid(), 'sent_at' => now(),
                ], $attrs));
                $m->business_id = $c->business_id;
                $m->save();

                return $m;
            }

            public function sendText(\App\Models\Conversation $c, string $body, ?\App\Models\User $sender, string $senderType = 'user', array $extra = []): \App\Models\Message
            {
                GrowthTestCase::$sent[] = ['out.sendText', $c->id, $body, $senderType];

                return $this->store($c, ['type' => 'text', 'text' => $body, 'sender_id' => $sender?->id, 'sender_type' => $senderType]);
            }

            public function sendTemplate(\App\Models\Conversation $c, \App\Models\MessageTemplate $t, array $components, ?\App\Models\User $sender, string $senderType = 'user'): \App\Models\Message
            {
                GrowthTestCase::$sent[] = ['out.sendTemplate', $c->id, $t->name, $components, $senderType];

                return $this->store($c, ['type' => 'template', 'template_id' => $t->id, 'payload' => ['components' => $components], 'sender_id' => $sender?->id, 'sender_type' => $senderType]);
            }

            public function sendMedia(\App\Models\Conversation $c, string $type, \App\Models\MediaUpload|string $media, ?string $caption, ?\App\Models\User $sender, string $senderType = 'user', array $extra = []): \App\Models\Message
            {
                GrowthTestCase::$sent[] = ['out.sendMedia', $c->id, $type, $caption, $senderType];

                return $this->store($c, ['type' => $type, 'text' => $caption, 'media_id' => $media instanceof \App\Models\MediaUpload ? $media->id : null, 'sender_id' => $sender?->id, 'sender_type' => $senderType]);
            }

            public function sendInteractive(\App\Models\Conversation $c, array $interactive, ?\App\Models\User $sender, string $senderType = 'bot'): \App\Models\Message
            {
                GrowthTestCase::$sent[] = ['out.sendInteractive', $c->id, $interactive, $senderType];

                return $this->store($c, ['type' => 'interactive', 'payload' => $interactive, 'sender_id' => $sender?->id, 'sender_type' => $senderType]);
            }
        });

        $this->app->instance(ClaudeClient::class, new class extends ClaudeClient
        {
            public function __construct() {}

            public function complete(string $system, array $messages, int $maxTokens = 1024, ?float $temperature = null): string
            {
                GrowthTestCase::$sent[] = ['claude.complete', $system, $messages];

                return GrowthTestCase::$claudeReply;
            }
        });

        $this->app->instance(NotificationService::class, new class extends NotificationService
        {
            public function __construct() {}

            public function notify(string $businessId, array|string $userIds, string $type, string $title, ?string $body = null, array $data = [])
            {
                GrowthTestCase::$sent[] = ['notify', $businessId, $userIds, $type, $title];

                return [];
            }
        });
    }
}
