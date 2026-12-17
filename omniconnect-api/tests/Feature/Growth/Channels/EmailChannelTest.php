<?php

namespace Tests\Feature\Growth\Channels;

use App\Exceptions\WhatsAppException;
use App\Models\Business;
use App\Models\BusinessUser;
use App\Models\ChannelConnection;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\EmailTemplate;
use App\Models\Message;
use App\Models\User;
use App\Services\Email\EmailAccount;
use App\Services\Email\EmailParser;
use App\Services\Email\HtmlSanitizer;
use App\Services\Email\MailboxClient;
use App\Services\Email\MailTransport;
use App\Services\Inbox\OutboundMessageService;
use App\Support\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Mime\Email;
use Tests\Feature\Core\CoreTestCase;

/** Email as an inbox channel (SMTP + IMAP behind fakes) and email templates. */
class EmailChannelTest extends CoreTestCase
{
    private FakeMailbox $mailbox;

    private FakeTransport $transport;

    private const SETTINGS = [
        'type' => 'email', 'email' => 'Help@Shop.test', 'from_name' => 'Shop help',
        'smtp_host' => 'smtp.shop.test', 'smtp_port' => 465, 'smtp_encryption' => 'ssl', 'smtp_password' => 'smtp-secret-1234',
        'imap_host' => 'imap.shop.test', 'imap_port' => 993, 'imap_encryption' => 'ssl', 'imap_password' => 'imap-secret-5678',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        $this->mailbox = new FakeMailbox;
        $this->transport = new FakeTransport;
        $this->app->instance(MailboxClient::class, $this->mailbox);
        $this->app->instance(MailTransport::class, $this->transport);
    }

    private function connect(): ChannelConnection
    {
        $id = $this->api()->postJson('/api/v1/channels', self::SETTINGS)->assertCreated()->json('data.id');

        return Tenant::run($this->business->id, fn () => ChannelConnection::findOrFail($id));
    }

    private static function mail(array $h, string $text = 'Hello', ?string $html = null, array $files = []): string
    {
        $headers = array_merge(['From' => 'Asha Rao <asha@customer.test>', 'To' => 'help@shop.test', 'Subject' => 'Order question',
            'Message-ID' => '<'.uniqid('m').'@customer.test>', 'Date' => now()->toRfc2822String(), 'MIME-Version' => '1.0'], $h);
        $head = collect($headers)->filter(fn ($v) => $v !== null)->map(fn ($v, $k) => "$k: $v")->implode("\r\n");
        if (! $html && ! $files) {
            return $head."\r\nContent-Type: text/plain; charset=utf-8\r\n\r\n".$text."\r\n";
        }
        $body = "--B1\r\nContent-Type: multipart/alternative; boundary=\"B2\"\r\n\r\n--B2\r\nContent-Type: text/plain; charset=utf-8\r\n\r\n$text\r\n";
        if ($html) {
            $body .= "--B2\r\nContent-Type: text/html; charset=utf-8\r\n\r\n$html\r\n";
        }
        $body .= "--B2--\r\n";
        foreach ($files as $name => [$mime, $bytes]) {
            $body .= "--B1\r\nContent-Type: $mime; name=\"$name\"\r\nContent-Disposition: attachment; filename=\"$name\"\r\nContent-Transfer-Encoding: base64\r\n\r\n".chunk_split(base64_encode($bytes))."\r\n";
        }

        return $head."\r\nContent-Type: multipart/mixed; boundary=\"B1\"\r\n\r\n".$body."--B1--\r\n";
    }

    private function poll(): void
    {
        Artisan::call('email:poll');
    }

    private function chat(): Conversation
    {
        return Tenant::run($this->business->id, fn () => Conversation::with('contact')->where('channel', 'email')->firstOrFail());
    }

    public function test_connecting_checks_both_servers_and_hides_the_passwords(): void
    {
        $this->createTenant(connected: false);
        $this->mailbox->fail = 'The IMAP server didn\'t accept this user name and password.';
        $this->api()->postJson('/api/v1/channels', self::SETTINGS)->assertStatus(422)->assertJsonPath('message', $this->mailbox->fail);
        $this->api()->postJson('/api/v1/channels/email/test', self::SETTINGS)->assertOk()
            ->assertJsonPath('data.smtp.ok', true)->assertJsonPath('data.imap.ok', false)->assertJsonPath('data.imap.error', $this->mailbox->fail);
        $this->api()->postJson('/api/v1/channels', ['type' => 'email', 'email' => 'help@shop.test'])->assertStatus(422)->assertJsonValidationErrors(['smtp_host', 'imap_password']);

        $this->mailbox->fail = null;
        $data = $this->api()->postJson('/api/v1/channels', self::SETTINGS)->assertCreated()->json('data');
        $this->assertSame('help@shop.test', $data['external_id']);
        $this->assertSame('Shop help', $data['name']);
        $this->assertSame('smtp.shop.test', $data['credentials']['smtp_host']);
        $this->assertSame('••••••••1234', $data['credentials']['smtp_password']);
        $this->assertNull($data['webhook_url']);
        $c = Tenant::run($this->business->id, fn () => ChannelConnection::findOrFail($data['id']));
        $this->assertStringNotContainsString('imap-secret', (string) $c->getRawOriginal('credentials'));
        $this->assertStringNotContainsString('secret', $this->api()->getJson('/api/v1/channels')->assertOk()->getContent());
        $this->assertSame('help@shop.test', $this->transport->checked[0]->email);

        // Testing a saved mailbox: an empty password keeps the saved one.
        $this->api()->postJson('/api/v1/channels/email/test', ['connection_id' => $c->id, 'smtp_host' => 'smtp2.shop.test'])->assertOk()->assertJsonPath('data.smtp.ok', true);
        $this->assertSame('smtp-secret-1234', end($this->transport->checked)->smtp['password']);
        $this->assertSame('smtp2.shop.test', end($this->transport->checked)->smtp['host']);

        // Editing: same address only; a new password is checked again.
        $this->api()->patchJson("/api/v1/channels/{$c->id}", ['smtp_password' => 'new-pass-9999', 'smtp_port' => 587, 'smtp_encryption' => 'tls'])->assertOk()
            ->assertJsonPath('data.credentials.smtp_password', '••••••••9999')->assertJsonPath('data.credentials.smtp_port', '587');
        $this->assertSame('tls', $c->fresh()->credentials['smtp_encryption']);
    }

    public function test_mail_arrives_once_matches_the_contact_and_is_cleaned(): void
    {
        $this->createTenant(connected: false);
        $c = $this->connect();
        $known = Tenant::run($this->business->id, fn () => Contact::create(['name' => 'Asha known', 'email' => 'ASHA@customer.test']));
        $raw = self::mail(['Message-ID' => '<first@customer.test>'], "Where is my order?\n\nOn Mon, 1 Dec 2026 Shop wrote:\n> old text",
            '<p onclick="steal()">Where is <b>my</b> order?<script>alert(1)</script><a href="javascript:alert(2)">x</a><img src="https://cdn.test/a.png"></p>',
            ['invoice.pdf' => ['application/pdf', "%PDF-1.4\n1 0 obj\n"]]);
        $this->mailbox->queue[] = [10, $raw];
        $this->poll();
        $this->assertNull($this->mailbox->calls[0]['after'], 'the first read goes by date');
        $this->assertTrue($this->mailbox->calls[0]['since']->lt(now()->subDays(2)));

        $chat = $this->chat();
        $this->assertSame($known->id, $chat->contact_id, 'joins the contact with this email, whatever the case');
        $this->assertStringStartsWith('Order question · Where is my order?', $chat->last_message_preview);
        $messages = Tenant::run($this->business->id, fn () => Message::where('conversation_id', $chat->id)->where('type', '!=', 'system')->orderBy('created_at')->get());
        $this->assertCount(2, $messages);
        $this->assertSame('Where is my order?', $messages[0]->text, 'the quoted earlier mail is cut');
        $html = $messages[0]->payload['email']['html'];
        $this->assertStringNotContainsString('script', $html);
        $this->assertStringNotContainsString('onclick', $html);
        $this->assertStringNotContainsString('javascript', $html);
        $this->assertStringContainsString('<b>my</b>', $html);
        $this->assertSame('document', $messages[1]->type);
        $this->assertSame('invoice.pdf', $messages[1]->media->original_name);

        $listed = collect($this->api()->getJson("/api/v1/conversations/{$chat->id}/messages")->assertOk()->json('data'))->keyBy('id');
        $this->assertSame('Order question', $listed[$messages[0]->id]['email']['subject']);
        $this->assertTrue($listed[$messages[0]->id]['email']['has_html']);
        $this->api()->getJson("/api/v1/email/messages/{$messages[0]->id}/html")->assertOk()->assertJsonPath('data.subject', 'Order question');

        // Next round reads after the last UID; the same mail seen again (renumbered box) is not stored twice.
        $this->mailbox->queue[] = [11, $raw];
        $this->mailbox->uidvalidity = 2;
        $this->poll();
        $this->assertSame(10, $this->mailbox->calls[1]['after']);
        $this->assertSame(2, Tenant::run($this->business->id, fn () => Message::where('conversation_id', $chat->id)->where('type', '!=', 'system')->count()));
        $this->assertSame(11, $c->fresh()->sync_state['last_uid']);
        $this->assertSame(1, Tenant::run($this->business->id, fn () => Contact::count()));
    }

    public function test_answers_go_out_in_the_thread_and_replies_point_back(): void
    {
        $this->createTenant(connected: false);
        $this->connect();
        $this->mailbox->queue[] = [1, self::mail(['Message-ID' => '<q1@customer.test>', 'References' => '<root@customer.test>', 'Subject' => 'Refund'])];
        $this->poll();
        $chat = $this->chat();
        $this->assertSame('asha@customer.test', $chat->contact->email);
        $this->assertSame('Asha Rao', $chat->contact->name);

        $out = $this->api()->postJson("/api/v1/conversations/{$chat->id}/messages", ['type' => 'text', 'text' => 'We are on it'])->assertCreated()->json('data');
        $this->assertSame('sent', $out['status']);
        $this->assertSame('Re: Refund', $out['email']['subject']);
        /** @var Email $sent */
        $sent = end($this->transport->sent);
        $this->assertSame('Re: Refund', $sent->getSubject());
        $this->assertSame('asha@customer.test', $sent->getTo()[0]->getAddress());
        $this->assertSame('help@shop.test', $sent->getFrom()[0]->getAddress());
        $this->assertSame('<q1@customer.test>', $sent->getHeaders()->get('In-Reply-To')->getBodyAsString());
        $this->assertSame('<root@customer.test> <q1@customer.test>', $sent->getHeaders()->get('References')->getBodyAsString());
        $this->assertFalse($sent->getHeaders()->has('Auto-Submitted'));
        $ourId = trim($sent->getHeaders()->get('Message-ID')->getBodyAsString(), '<>');

        // A new subject starts a new thread.
        $this->api()->postJson("/api/v1/conversations/{$chat->id}/messages", ['type' => 'text', 'text' => 'Also', 'subject' => 'Your invoice'])->assertCreated();
        $this->assertSame('Your invoice', end($this->transport->sent)->getSubject());
        $this->assertFalse(end($this->transport->sent)->getHeaders()->has('In-Reply-To'));

        // The customer answers our first reply.
        $this->mailbox->queue[] = [2, self::mail(['Message-ID' => '<q2@customer.test>', 'In-Reply-To' => "<$ourId>", 'Subject' => 'Re: Refund'])];
        $this->poll();
        $last = Tenant::run($this->business->id, fn () => Message::where('conversation_id', $chat->id)->where('direction', 'inbound')->latest('created_at')->first());
        $first = Tenant::run($this->business->id, fn () => Message::find($out['id']));
        $this->assertSame($first->wamid, $last->reply_to_wamid);

        // A bot answer says it is automatic (RFC 3834).
        Tenant::run($this->business->id, fn () => app(OutboundMessageService::class)->sendText($chat->fresh(), 'Thanks!', null, 'bot'));
        $this->assertSame('auto-replied', end($this->transport->sent)->getHeaders()->get('Auto-Submitted')->getBodyAsString());
    }

    public function test_no_loops_with_machines_our_own_mail_or_bounces(): void
    {
        $this->createTenant(connected: false);
        $c = $this->connect();
        $this->mailbox->queue = [
            [1, self::mail(['From' => 'Promo <news@brand.test>', 'Precedence' => 'bulk'])],
            [2, self::mail(['From' => 'robot@else.test', 'Auto-Submitted' => 'auto-replied'])],
            [3, self::mail(['From' => 'Shop <help@shop.test>'])],
        ];
        $this->poll();
        $this->assertSame(0, Tenant::run($this->business->id, fn () => Contact::count() + Conversation::count()));
        $this->assertSame(3, $c->fresh()->sync_state['last_uid']);

        // A known customer's out-of-office is kept, but marked and never answered by automation.
        $this->mailbox->queue[] = [4, self::mail(['Message-ID' => '<real@customer.test>'])];
        $this->poll();
        $chat = $this->chat();
        $this->mailbox->queue[] = [5, self::mail(['Auto-Submitted' => 'auto-replied', 'Subject' => 'Out of office'])];
        $this->poll();
        $auto = Tenant::run($this->business->id, fn () => Message::where('conversation_id', $chat->id)->where('direction', 'inbound')->latest('created_at')->first());
        $this->assertSame('auto-submitted', $auto->payload['email']['automated']);

        // A bounce marks what we sent as not delivered and makes no chat.
        $out = $this->api()->postJson("/api/v1/conversations/{$chat->id}/messages", ['type' => 'text', 'text' => 'Hello'])->json('data');
        $id = trim(end($this->transport->sent)->getHeaders()->get('Message-ID')->getBodyAsString(), '<>');
        $bounce = "From: Mail Delivery System <MAILER-DAEMON@mx.test>\r\nTo: help@shop.test\r\nSubject: Undelivered\r\nMessage-ID: <b1@mx.test>\r\n"
            ."Content-Type: multipart/report; report-type=delivery-status; boundary=\"R\"\r\n\r\n--R\r\nContent-Type: text/plain\r\n\r\nFailed.\r\n"
            ."--R\r\nContent-Type: text/rfc822-headers\r\n\r\nMessage-ID: <$id>\r\nSubject: Re: Order question\r\n--R--\r\n";
        $this->mailbox->queue[] = [6, $bounce];
        $this->poll();
        $this->assertSame('failed', Tenant::run($this->business->id, fn () => Message::find($out['id'])->status));
        $this->assertSame(1, Tenant::run($this->business->id, fn () => Conversation::count()));
    }

    public function test_a_switched_off_mailbox_is_not_read_and_sends_nothing(): void
    {
        $this->createTenant(connected: false);
        $c = $this->connect();
        $this->mailbox->queue[] = [1, self::mail([])];
        $this->poll();
        $chat = $this->chat();
        $this->api()->patchJson("/api/v1/channels/{$c->id}", ['is_enabled' => false])->assertOk()->assertJsonPath('data.is_enabled', false);

        $calls = count($this->mailbox->calls);
        $this->mailbox->queue[] = [2, self::mail([])];
        $this->poll();
        $this->assertCount($calls, $this->mailbox->calls, 'not read while off');
        $this->api()->postJson("/api/v1/channels/{$c->id}/email/sync")->assertStatus(409);
        $sent = count($this->transport->sent);
        $m = $this->api()->postJson("/api/v1/conversations/{$chat->id}/messages", ['type' => 'text', 'text' => 'Hi'])->json('data');
        $this->assertSame('failed', $m['status']);
        $this->assertCount($sent, $this->transport->sent);

        // Back on: the mail that waited on the server comes in.
        $this->api()->patchJson("/api/v1/channels/{$c->id}", ['is_enabled' => true])->assertOk();
        $this->api()->postJson("/api/v1/channels/{$c->id}/email/sync")->assertOk()->assertJsonPath('data.stored', 1);
    }

    public function test_mailbox_errors_are_shown_on_the_channel(): void
    {
        $this->createTenant(connected: false);
        $c = $this->connect();
        $this->mailbox->fail = 'Could not reach the IMAP server imap.shop.test on port 993.';
        $this->poll();
        $this->assertSame($this->mailbox->fail, $c->fresh()->last_error);
        $this->mailbox->fail = null;
        $this->poll();
        $this->assertNull($c->fresh()->last_error);
    }

    public function test_new_email_chat_to_an_address_with_a_subject(): void
    {
        $this->createTenant(connected: false);
        $c = $this->connect();
        $this->api()->getJson('/api/v1/conversations/channels')->assertOk()->assertJsonPath('data.1.reach', 'any_email');
        $data = $this->api()->postJson('/api/v1/conversations', ['connection_id' => $c->id, 'email' => 'New@Person.test', 'name' => 'New person',
            'subject' => 'Welcome', 'text' => 'Hi there'])->assertSuccessful()->json('data');
        $this->assertSame('email', $data['channel']);
        $this->assertSame('Welcome', end($this->transport->sent)->getSubject());
        $this->assertSame('new@person.test', end($this->transport->sent)->getTo()[0]->getAddress());
        $this->api()->postJson('/api/v1/conversations', ['connection_id' => $c->id, 'email' => 'new@person.test', 'text' => 'Again'])->assertSuccessful();
        $this->assertSame(1, Tenant::run($this->business->id, fn () => Contact::count()));
        $this->assertSame('Re: Welcome', end($this->transport->sent)->getSubject());
    }

    public function test_templates_render_merge_tags_safely_and_send(): void
    {
        $this->createTenant(connected: false);
        $c = $this->connect();
        $blocks = [
            ['type' => 'title', 'text' => 'Hi {{first_name}}'],
            ['type' => 'text', 'text' => "Thanks for shopping at {{business_name}}.\nSee you."],
            ['type' => 'image', 'url' => 'https://cdn.test/banner.png', 'alt' => 'Banner'],
            ['type' => 'button', 'label' => 'Track order', 'url' => 'https://shop.test/track?e={{email}}'],
            ['type' => 'divider'],
            ['type' => 'footer', 'text' => 'You get this because you wrote to us.'],
        ];
        $this->api()->postJson('/api/v1/email-templates', ['name' => 'Bad', 'subject' => 'x', 'blocks' => [['type' => 'image', 'url' => 'http://x.test/a.png']]])
            ->assertStatus(422)->assertJsonValidationErrors(['blocks.0.url']);
        $this->api()->postJson('/api/v1/email-templates', ['name' => 'Bad', 'subject' => 'x', 'blocks' => [['type' => 'button', 'label' => 'Go', 'url' => 'javascript:alert(1)']]])
            ->assertStatus(422);
        $t = $this->api()->postJson('/api/v1/email-templates', ['name' => 'Thanks', 'subject' => 'Thank you, {{first_name}}', 'blocks' => $blocks])->assertCreated()->json('data');
        $this->api()->postJson('/api/v1/email-templates', ['name' => 'Thanks', 'subject' => 'x', 'blocks' => $blocks])->assertStatus(422)->assertJsonValidationErrors('name');
        $this->api()->getJson('/api/v1/email-templates')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.block_count', 6);
        $this->api()->getJson('/api/v1/email-templates/merge-tags')->assertOk()->assertJsonFragment(['tag' => '{{first_name}}']);

        $preview = $this->api()->postJson('/api/v1/email-templates/preview', ['subject' => 'Hi {{first_name}}', 'blocks' => $blocks])->assertOk()->json('data');
        $this->assertSame('Hi Asha', $preview['subject']);
        $this->assertStringContainsString('Thanks for shopping at Core Biz.<br>', $preview['html']);
        $this->assertStringContainsString('Track order: https://shop.test/track?e=asha@example.com', $preview['text']);

        $this->api()->postJson("/api/v1/email-templates/{$t['id']}/test-send", ['connection_id' => $c->id, 'to' => 'me@shop.test'])->assertOk();
        $this->assertSame('[Test] Thank you, Asha', end($this->transport->sent)->getSubject());

        // Into a chat, filled in for the customer; their name is escaped in the HTML.
        $this->mailbox->queue[] = [1, self::mail(['From' => '"<b>Eve</b> Doe" <eve@customer.test>'])];
        $this->poll();
        $chat = $this->chat();
        $m = $this->api()->postJson("/api/v1/email-templates/{$t['id']}/send", ['conversation_id' => $chat->id])->assertCreated()->json('data');
        $this->assertSame('Thank you, <b>Eve</b>', $m['email']['subject']);
        $html = end($this->transport->sent)->getHtmlBody();
        $this->assertStringContainsString('Hi &lt;b&gt;Eve&lt;/b&gt;', $html);
        $this->assertStringContainsString('https://shop.test/track?e=eve@customer.test', $html);
        $this->assertSame('Thank you, <b>Eve</b>', end($this->transport->sent)->getSubject());
        $this->api()->getJson("/api/v1/email/messages/{$m['id']}/html")->assertOk();

        $this->api()->patchJson("/api/v1/email-templates/{$t['id']}", ['subject' => 'Changed'])->assertOk()->assertJsonPath('data.subject', 'Changed');
        $this->api()->deleteJson("/api/v1/email-templates/{$t['id']}")->assertOk();
    }

    public function test_workspaces_and_members_see_only_their_own(): void
    {
        $this->createTenant(connected: false);
        $c = $this->connect();
        $this->mailbox->queue[] = [1, self::mail([])];
        $this->poll();
        $message = Tenant::run($this->business->id, fn () => Message::where('direction', 'inbound')->firstOrFail());
        $t = $this->api()->postJson('/api/v1/email-templates', ['name' => 'Mine', 'subject' => 'x', 'blocks' => [['type' => 'divider']]])->json('data');
        $firstBusiness = $this->business;

        // A member without the email channel.
        $user = User::create(['name' => 'Agent', 'email' => uniqid('a').'@example.com', 'password' => 'Password123', 'is_email_verified' => true]);
        BusinessUser::create(['business_id' => $firstBusiness->id, 'user_id' => $user->id, 'roles' => ['operator'], 'channel_access' => ['whatsapp'], 'accepted_at' => now(), 'is_active' => true]);
        $tok = $user->createToken('t');
        $tok->accessToken->forceFill(['business_id' => $firstBusiness->id])->save();
        $agent = ['Authorization' => 'Bearer '.$tok->plainTextToken, 'Accept' => 'application/json'];
        $this->app['auth']->forgetGuards();
        $this->getJson("/api/v1/email/messages/{$message->id}/html", $agent)->assertNotFound();
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/channels/email/test', self::SETTINGS, $agent)->assertForbidden();
        $this->app['auth']->forgetGuards();

        // Another workspace.
        $this->createTenant(connected: false);
        $this->assertNotSame($firstBusiness->id, $this->business->id);
        $this->api()->getJson("/api/v1/email-templates/{$t['id']}")->assertNotFound();
        $this->api()->getJson('/api/v1/email-templates')->assertOk()->assertJsonCount(0, 'data');
        $this->api()->postJson("/api/v1/channels/{$c->id}/email/sync")->assertNotFound();
        $this->api()->getJson("/api/v1/email/messages/{$message->id}/html")->assertNotFound();
        // The same mailbox can't be connected to a second workspace.
        $this->api()->postJson('/api/v1/channels', self::SETTINGS)->assertStatus(409);
        $this->assertSame(1, EmailTemplate::withoutGlobalScopes()->count());
        $this->assertSame(1, Business::count() - 1);
    }

    public function test_parser_and_sanitiser_details(): void
    {
        $p = (new EmailParser)->parse("From: =?UTF-8?Q?J=C3=BCrgen_M?= <J@Example.com>\r\nSubject: =?UTF-8?Q?Gr=C3=BC=C3=9Fe_aus?= Berlin\r\n"
            ."Message-ID: <x1@example.com>\r\nIn-Reply-To: <p@shop.test>\r\nReferences: <r@shop.test>\r\n <p@shop.test>\r\nContent-Type: text/plain\r\n\r\nHallo\r\n");
        $this->assertSame('Jürgen M', $p['from']['name']);
        $this->assertSame('j@example.com', $p['from']['email']);
        $this->assertSame('Grüße aus Berlin', $p['subject']);
        $this->assertSame(['r@shop.test', 'p@shop.test'], $p['references']);
        $this->assertNull($p['automated']);

        $clean = HtmlSanitizer::clean('<div style="background:url(https://t.test/x)">a</div><a href="https://ok.test" onmouseover="x()">ok</a><iframe src="https://e.test"></iframe><img src="http://plain.test/a.png">');
        $this->assertSame('<div>a</div><a href="https://ok.test" target="_blank" rel="noopener noreferrer nofollow">ok</a><img>', $clean);
        $this->assertSame('Thanks!', EmailParser::withoutQuote("Thanks!\n\n-----Original Message-----\nFrom: shop"));
        $this->assertSame('Ok', EmailParser::withoutQuote("Ok\n> earlier\n> text"));

        $this->expectException(WhatsAppException::class);
        config(['services.email_channel.allow_private_hosts' => false]);
        EmailAccount::guardHost('127.0.0.1', 'SMTP');
    }
}

class FakeMailbox implements MailboxClient
{
    /** @var array<int, array{0: int, 1: string}> [uid, raw] on the server */
    public array $queue = [];

    public array $calls = [];

    public int $uidvalidity = 1;

    public ?string $fail = null;

    public function check(EmailAccount $account): void
    {
        if ($this->fail) {
            throw new WhatsAppException($this->fail, null, 422);
        }
    }

    public function fetch(EmailAccount $account, ?int $afterUid, \DateTimeInterface $since, int $limit): array
    {
        $this->calls[] = ['after' => $afterUid, 'since' => Carbon::instance($since)];
        $this->check($account);
        $new = array_filter($this->queue, fn ($m) => $afterUid === null || $m[0] > $afterUid);
        $messages = array_values(array_map(fn ($m) => ['uid' => $m[0], 'raw' => $m[1]], $new));

        return ['uidvalidity' => $this->uidvalidity, 'messages' => $messages];
    }
}

class FakeTransport implements MailTransport
{
    /** @var EmailAccount[] */
    public array $checked = [];

    /** @var Email[] */
    public array $sent = [];

    public function check(EmailAccount $account): void
    {
        $this->checked[] = $account;
    }

    public function send(EmailAccount $account, Email $email): void
    {
        $this->sent[] = $email;
    }
}
