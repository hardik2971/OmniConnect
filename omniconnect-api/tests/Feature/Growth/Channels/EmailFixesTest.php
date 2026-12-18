<?php

namespace Tests\Feature\Growth\Channels;

use App\Models\Business;
use App\Models\CampaignContact;
use App\Models\ChannelConnection;
use App\Models\ChannelIdentity;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Services\Email\EmailAccount;
use App\Services\Email\EmailInboxService;
use App\Services\Email\EmailUnsubscribe;
use App\Services\Email\MailboxClient;
use App\Services\Email\MailTransport;
use App\Services\Inbox\InboundMessageService;
use App\Support\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Mime\Email;
use Tests\Feature\Core\CoreTestCase;

/** Fixes: mail that fails is read again (not lost), and campaign mail has a subject, a template and an unsubscribe link. */
class EmailFixesTest extends CoreTestCase
{
    private FixesMailbox $mailbox;

    private FixesTransport $transport;

    private const SETTINGS = [
        'type' => 'email', 'email' => 'help@shop.test', 'from_name' => 'Shop help',
        'smtp_host' => 'smtp.shop.test', 'smtp_port' => 465, 'smtp_encryption' => 'ssl', 'smtp_password' => 'smtp-secret-1234',
        'imap_host' => 'imap.shop.test', 'imap_port' => 993, 'imap_encryption' => 'ssl', 'imap_password' => 'imap-secret-5678',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        $this->mailbox = new FixesMailbox;
        $this->transport = new FixesTransport;
        $this->app->instance(MailboxClient::class, $this->mailbox);
        $this->app->instance(MailTransport::class, $this->transport);
        FlakyInbound::$fail = [];
        $this->app->bind(InboundMessageService::class, FlakyInbound::class);
        $this->createTenant(connected: false);
    }

    private function connect(): ChannelConnection
    {
        $id = $this->api()->postJson('/api/v1/channels', self::SETTINGS)->assertCreated()->json('data.id');

        return Tenant::run($this->business->id, fn () => ChannelConnection::findOrFail($id));
    }

    private static function mail(string $subject, string $from = 'asha@customer.test'): string
    {
        return "From: Asha <$from>\r\nTo: help@shop.test\r\nSubject: $subject\r\nMessage-ID: <".md5($subject.$from)."@customer.test>\r\n"
            .'Date: '.now()->toRfc2822String()."\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=utf-8\r\n\r\nAbout $subject\r\n";
    }

    private function inbound(): array
    {
        return Tenant::run($this->business->id, fn () => Message::where('direction', 'inbound')->where('wamid', 'not like', '%#%')
            ->orderBy('created_at')->get()->map(fn ($m) => $m->payload['email']['subject'])->all());
    }

    private function state(ChannelConnection $c): array
    {
        return (array) $c->fresh()->sync_state;
    }

    // ── 1. polling ────────────────────────────────────────────────────────────

    public function test_a_mail_that_fails_for_a_moment_is_read_again_not_lost(): void
    {
        $c = $this->connect();
        $this->mailbox->queue = [[5, self::mail('First')], [6, self::mail('Busy')], [7, self::mail('Third')]];
        FlakyInbound::$fail['Busy'] = ['times' => 1, 'after' => false]; // e.g. the lock wait timed out

        Artisan::call('email:poll');
        $this->assertSame(['First'], $this->inbound(), 'the read stops at the failing mail');
        $state = $this->state($c);
        $this->assertSame(5, $state['last_uid'], 'the last-read UID stays before the failing mail');
        $this->assertSame(6, $state['failed_uid']);
        $this->assertSame(1, $state['failed_tries']);

        Artisan::call('email:poll');
        $this->assertSame(['First', 'Busy', 'Third'], $this->inbound());
        $state = $this->state($c);
        $this->assertSame(7, $state['last_uid']);
        $this->assertArrayNotHasKey('failed_uid', $state);
    }

    public function test_reading_a_mail_again_after_it_was_half_stored_makes_no_duplicate(): void
    {
        $c = $this->connect();
        $this->mailbox->queue = [[1, self::mail('Half')]];
        FlakyInbound::$fail['Half'] = ['times' => 1, 'after' => true]; // saved, then something after it failed

        Artisan::call('email:poll');
        Artisan::call('email:poll');
        Artisan::call('email:poll');
        $this->assertSame(['Half'], $this->inbound());
        $this->assertSame(1, $this->state($c)['last_uid']);
    }

    public function test_a_mail_that_always_fails_is_passed_over_after_the_last_try(): void
    {
        $c = $this->connect();
        $this->mailbox->queue = [[3, self::mail('Broken')], [4, self::mail('Next')]];
        FlakyInbound::$fail['Broken'] = ['times' => 999, 'after' => false];

        for ($i = 1; $i < EmailInboxService::MAX_TRIES; $i++) {
            Artisan::call('email:poll');
            $this->assertSame([], $this->inbound());
            $this->assertSame($i, $this->state($c)['failed_tries']);
            $this->assertNull($this->state($c)['last_uid']);
        }
        Artisan::call('email:poll');
        $this->assertSame(['Next'], $this->inbound(), 'the mailbox is not held up for good');
        $this->assertSame(4, $this->state($c)['last_uid']);
        $this->assertArrayNotHasKey('failed_uid', $this->state($c));
    }

    // ── 2. campaign mail ──────────────────────────────────────────────────────

    /** A contact who wrote to the mailbox (email campaigns reach people on the channel). */
    private function onMailbox(ChannelConnection $c, string $name, string $email, array $attrs = []): Contact
    {
        return Tenant::run($this->business->id, function () use ($c, $name, $email, $attrs) {
            $contact = Contact::create(['name' => $name, 'email' => $email, 'allow_campaign' => true] + $attrs);
            ChannelIdentity::create(['channel_connection_id' => $c->id, 'contact_id' => $contact->id, 'external_id' => $email, 'last_seen_at' => now()]);

            return $contact;
        });
    }

    private function launch(array $body): string
    {
        $id = $this->api()->postJson('/api/v1/campaigns', $body + ['name' => 'Spring sale', 'audience_type' => 'all_contacts'])->assertCreated()->json('data.id');
        $this->api()->postJson("/api/v1/campaigns/{$id}/send-now")->assertOk();

        return $id;
    }

    public function test_campaign_mail_has_the_campaign_subject_and_an_unsubscribe_link(): void
    {
        $c = $this->connect();
        $asha = $this->onMailbox($c, 'Asha Rao', 'asha@customer.test');

        $this->api()->postJson('/api/v1/campaigns', ['name' => 'No subject', 'audience_type' => 'all_contacts', 'channel_connection_id' => $c->id, 'message_body' => 'Hi'])
            ->assertStatus(422)->assertJsonValidationErrors('email_subject');

        $id = $this->launch(['channel_connection_id' => $c->id, 'message_body' => 'Hello {{contact.first_name}}, 20% off today.', 'email_subject' => 'Spring sale for {{contact.first_name}}']);
        $this->api()->getJson("/api/v1/campaigns/{$id}")->assertOk()->assertJsonPath('data.email_subject', 'Spring sale for {{contact.first_name}}');

        /** @var Email $sent */
        $sent = end($this->transport->sent);
        $this->assertSame('Spring sale for Asha', $sent->getSubject());
        $this->assertFalse($sent->getHeaders()->has('In-Reply-To'));
        $token = EmailUnsubscribe::token($this->business->id, $asha->id);
        $this->assertSame('<'.EmailUnsubscribe::oneClickUrl($this->business->id, $asha->id).'>', $sent->getHeaders()->get('List-Unsubscribe')->getBodyAsString());
        $this->assertStringContainsString('/api/v1/email/unsubscribe?token='.rawurlencode($token), $sent->getHeaders()->get('List-Unsubscribe')->getBodyAsString());
        $this->assertSame('List-Unsubscribe=One-Click', $sent->getHeaders()->get('List-Unsubscribe-Post')->getBodyAsString());
        $page = EmailUnsubscribe::pageUrl($this->business->id, $asha->id);
        $this->assertStringContainsString('/unsubscribe?token=', $page);
        $this->assertStringContainsString('Hello Asha, 20% off today.', $sent->getTextBody());
        $this->assertStringContainsString($page, $sent->getTextBody());
        $this->assertStringContainsString('href="'.e($page).'"', $sent->getHtmlBody());
        $this->assertSame('sent', Tenant::run($this->business->id, fn () => CampaignContact::where('campaign_id', $id)->value('status')));
    }

    public function test_a_campaign_can_send_an_email_template(): void
    {
        $c = $this->connect();
        $this->onMailbox($c, 'Asha Rao', 'asha@customer.test');
        $t = $this->api()->postJson('/api/v1/email-templates', ['name' => 'Sale', 'subject' => 'Big sale, {{first_name}}',
            'blocks' => [['type' => 'title', 'text' => 'Hi {{first_name}}'], ['type' => 'text', 'text' => 'Everything is half price.']]])->assertCreated()->json('data');

        // The template's subject is used when the campaign has none.
        $this->launch(['channel_connection_id' => $c->id, 'message_body' => 'Sale today', 'email_template_id' => $t['id']]);
        $sent = end($this->transport->sent);
        $this->assertSame('Big sale, Asha', $sent->getSubject());
        $this->assertStringContainsString('Hi Asha', $sent->getHtmlBody());
        $this->assertStringContainsString('unsubscribe', $sent->getHtmlBody());
        $this->assertTrue($sent->getHeaders()->has('List-Unsubscribe'));

        // Another workspace's template can't be used.
        $this->api()->postJson('/api/v1/campaigns', ['name' => 'X', 'audience_type' => 'all_contacts', 'channel_connection_id' => $c->id,
            'message_body' => 'x', 'email_template_id' => '00000000-0000-4000-8000-000000000000'])->assertStatus(422)->assertJsonValidationErrors('email_template_id');
    }

    public function test_unsubscribing_by_link_or_one_click_stops_campaign_mail(): void
    {
        $c = $this->connect();
        $asha = $this->onMailbox($c, 'Asha Rao', 'asha@customer.test');
        $ravi = $this->onMailbox($c, 'Ravi', 'ravi@customer.test');
        $token = EmailUnsubscribe::token($this->business->id, $asha->id);

        // The page asks first: reading the link changes nothing.
        $this->getJson('/api/v1/email/unsubscribe?token='.rawurlencode($token))->assertOk()
            ->assertJsonPath('data.business_name', 'Core Biz')->assertJsonPath('data.unsubscribed', false);
        $this->assertFalse((bool) Tenant::run($this->business->id, fn () => $asha->fresh()->email_opted_out));

        // Mail programs' one-click unsubscribe: a form post to the List-Unsubscribe link.
        $this->call('POST', '/api/v1/email/unsubscribe?token='.rawurlencode($token), ['List-Unsubscribe' => 'One-Click'])
            ->assertOk()->assertJsonPath('data.unsubscribed', true);
        // Only campaign mail stops (email_opted_out); other channels keep allow_campaign.
        $this->assertTrue((bool) Tenant::run($this->business->id, fn () => $asha->fresh()->email_opted_out));
        $this->assertTrue((bool) Tenant::run($this->business->id, fn () => $asha->fresh()->allow_campaign));
        // The page's button (JSON body) works too, and again is harmless.
        $this->postJson('/api/v1/email/unsubscribe', ['token' => $token])->assertOk();

        // A changed or foreign token does nothing.
        $this->postJson('/api/v1/email/unsubscribe', ['token' => $this->business->id.'.'.$ravi->id.'.'.substr($token, -40)])->assertNotFound();
        $this->postJson('/api/v1/email/unsubscribe', ['token' => 'nonsense'])->assertNotFound();
        $this->assertFalse((bool) Tenant::run($this->business->id, fn () => $ravi->fresh()->email_opted_out));

        $before = count($this->transport->sent);
        $this->launch(['channel_connection_id' => $c->id, 'message_body' => 'News', 'email_subject' => 'News']);
        $to = array_map(fn (Email $e) => $e->getTo()[0]->getAddress(), array_slice($this->transport->sent, $before));
        $this->assertSame(['ravi@customer.test'], $to, 'the unsubscribed contact gets no campaign mail');
    }
}

/** Makes chosen mails (by subject) fail: before saving (a lock or database hiccup), or after saving. */
class FlakyInbound extends InboundMessageService
{
    /** @var array<string, array{times: int, after: bool}> */
    public static array $fail = [];

    public function store(Business $business, Contact $contact, Conversation $conversation, bool $isNew, array $attrs, Carbon $at, bool $automate = true): Message
    {
        $subject = $attrs['payload']['email']['subject'] ?? '';
        $rule = self::$fail[$subject] ?? null;
        if ($rule && $rule['times'] > 0) {
            self::$fail[$subject]['times']--;
            if (! $rule['after']) {
                throw new \RuntimeException('Lock wait timeout');
            }
            parent::store($business, $contact, $conversation, $isNew, $attrs, $at, $automate);
            throw new \RuntimeException('Failed after saving');
        }

        return parent::store($business, $contact, $conversation, $isNew, $attrs, $at, $automate);
    }
}

class FixesMailbox implements MailboxClient
{
    /** @var array<int, array{0: int, 1: string}> */
    public array $queue = [];

    public function check(EmailAccount $account): void {}

    public function fetch(EmailAccount $account, ?int $afterUid, \DateTimeInterface $since, int $limit): array
    {
        $new = array_filter($this->queue, fn ($m) => $afterUid === null || $m[0] > $afterUid);

        return ['uidvalidity' => 1, 'messages' => array_values(array_map(fn ($m) => ['uid' => $m[0], 'raw' => $m[1]], $new))];
    }
}

class FixesTransport implements MailTransport
{
    /** @var Email[] */
    public array $sent = [];

    public function check(EmailAccount $account): void {}

    public function send(EmailAccount $account, Email $email): void
    {
        $this->sent[] = $email;
    }
}
