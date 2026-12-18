<?php

namespace Tests\Feature\Growth;

use App\Models\Business;
use App\Models\BusinessUser;
use App\Models\CampaignContact;
use App\Models\ChannelConnection;
use App\Models\ChannelIdentity;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\ConversationPin;
use App\Models\Message;
use App\Models\Subscription;
use App\Models\SubscriptionPayment;
use App\Models\User;
use App\Services\Email\EmailAccount;
use App\Services\Email\EmailUnsubscribe;
use App\Services\Email\MailboxClient;
use App\Services\Email\MailTransport;
use App\Support\Tenant;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Smalot\PdfParser\Parser;
use Symfony\Component\Mime\Email;
use Tests\Feature\Core\CoreTestCase;

/**
 * Seventh round: email-only unsubscribe, editing a contact's number, the inbox channel tabs and paging past 100 chats,
 * and invoices as PDF.
 */
class InboxBillingUnsubscribeTest extends CoreTestCase
{
    private InboxBillingTransport $transport;

    /** @var array<int, array{0: string, 1: string}> [service, to] */
    private array $out = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->transport = new InboxBillingTransport;
        $this->app->instance(MailTransport::class, $this->transport);
        $this->app->instance(MailboxClient::class, new InboxBillingMailbox);
        $this->createTenant();
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(function ($r) {
            if (str_contains($r->url(), 'api.twilio.com')) {
                parse_str($r->body(), $form);
                $this->out[] = ['sms', (string) ($form['To'] ?? '')];

                return Http::response(['sid' => 'SM'.count($this->out)]);
            }
            $body = json_decode($r->body(), true) ?: [];
            if (str_contains($r->url(), '/messages')) {
                $this->out[] = ['whatsapp', (string) ($body['to'] ?? '')];

                return Http::response(['messaging_product' => 'whatsapp', 'messages' => [['id' => 'wamid.X'.count($this->out)]]]);
            }

            return Http::response(['success' => true]);
        });
    }

    private function inTenant(callable $fn): mixed
    {
        return Tenant::run($this->business->id, $fn);
    }

    private function member(array $roles, ?array $access = null, ?string $businessId = null): string
    {
        $user = User::create(['name' => 'Member '.uniqid(), 'email' => uniqid('m').'@example.com', 'password' => 'Password123', 'is_email_verified' => true]);
        BusinessUser::create(['business_id' => $businessId ?? $this->business->id, 'user_id' => $user->id, 'roles' => $roles, 'channel_access' => $access, 'accepted_at' => now(), 'is_active' => true]);
        $t = $user->createToken('test');
        $t->accessToken->forceFill(['business_id' => $businessId ?? $this->business->id])->save();

        return $t->plainTextToken;
    }

    private function as(string $token): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json']);
    }

    private function emailChannel(): ChannelConnection
    {
        $id = $this->api()->postJson('/api/v1/channels', [
            'type' => 'email', 'email' => 'help@shop.test', 'from_name' => 'Shop help',
            'smtp_host' => 'smtp.shop.test', 'smtp_port' => 465, 'smtp_encryption' => 'ssl', 'smtp_password' => 'smtp-secret-1234',
            'imap_host' => 'imap.shop.test', 'imap_port' => 993, 'imap_encryption' => 'ssl', 'imap_password' => 'imap-secret-5678',
        ])->assertCreated()->json('data.id');

        return $this->inTenant(fn () => ChannelConnection::findOrFail($id));
    }

    private function smsChannel(): ChannelConnection
    {
        return $this->inTenant(fn () => ChannelConnection::create(['type' => 'sms', 'name' => 'Shop SMS', 'external_id' => '+15550001111', 'status' => 'connected',
            'credentials' => ['account_sid' => 'AC'.str_repeat('a', 32), 'auth_token' => 'secret', 'number_sid' => 'PN1']]));
    }

    // ── 1. Email-only unsubscribe ──────────────────────────────────────────────

    public function test_unsubscribing_from_mail_stops_only_email_and_the_campaign_falls_back_to_the_next_channel(): void
    {
        $email = $this->emailChannel();
        $sms = $this->smsChannel();
        [$asha, $ravi] = $this->inTenant(function () use ($email) {
            $people = [];
            foreach ([['Asha', 'asha@customer.test', '919800000001'], ['Ravi', 'ravi@customer.test', '919800000002']] as [$name, $address, $waId]) {
                $c = Contact::create(['name' => $name, 'email' => $address, 'wa_id' => $waId, 'allow_campaign' => true]);
                ChannelIdentity::create(['channel_connection_id' => $email->id, 'contact_id' => $c->id, 'external_id' => $address, 'last_seen_at' => now()]);
                $people[] = $c;
            }

            return $people;
        });

        $token = EmailUnsubscribe::token($this->business->id, $asha->id);
        $this->getJson('/api/v1/email/unsubscribe?token='.rawurlencode($token))->assertOk()->assertJsonPath('data.unsubscribed', false);
        $this->postJson('/api/v1/email/unsubscribe', ['token' => $token])->assertOk()->assertJsonPath('data.unsubscribed', true);
        $this->getJson('/api/v1/email/unsubscribe?token='.rawurlencode($token))->assertOk()->assertJsonPath('data.unsubscribed', true);

        $fresh = $this->inTenant(fn () => $asha->fresh());
        $this->assertTrue($fresh->email_opted_out, 'the email opt-out is set');
        $this->assertNotNull($fresh->email_opted_out_at);
        $this->assertTrue($fresh->allow_campaign, 'other channels still allowed');
        $this->api()->getJson("/api/v1/contacts/{$asha->id}")->assertOk()->assertJsonPath('data.email_opted_out', true)->assertJsonPath('data.allow_campaign', true);

        $id = $this->api()->postJson('/api/v1/campaigns', ['name' => 'Sale', 'audience_type' => 'all_contacts', 'schedule_type' => 'now',
            'channel_connection_id' => $email->id, 'fallback_channels' => [$sms->id], 'message_body' => 'Sale today', 'email_subject' => 'Sale'])
            ->assertCreated()->json('data.id');
        $this->api()->postJson("/api/v1/campaigns/{$id}/send-now")->assertOk();

        $mailedTo = array_map(fn (Email $e) => $e->getTo()[0]->getAddress(), $this->transport->sent);
        $this->assertSame(['ravi@customer.test'], $mailedTo, 'no campaign mail to the unsubscribed contact');
        $this->assertSame([['sms', '+919800000001']], $this->out, 'she gets the campaign on the next channel instead');

        $row = $this->inTenant(fn () => CampaignContact::where('campaign_id', $id)->where('contact_id', $asha->id)->firstOrFail());
        $this->assertSame('sent', $row->status);
        $this->assertSame($sms->id, $row->channel);
        $this->assertSame('email_unsubscribed', $row->attempts[0]['reason']);

        // With no other channel she is left out of the audience; the others still get the mail.
        $this->transport->sent = [];
        $only = $this->api()->postJson('/api/v1/campaigns', ['name' => 'Mail only', 'audience_type' => 'all_contacts', 'schedule_type' => 'now',
            'channel_connection_id' => $email->id, 'message_body' => 'News', 'email_subject' => 'News'])->assertCreated()->json('data.id');
        $this->api()->postJson("/api/v1/campaigns/{$only}/send-now")->assertOk();
        $this->assertSame(['ravi@customer.test'], array_map(fn (Email $e) => $e->getTo()[0]->getAddress(), $this->transport->sent));
        $this->assertNotSame('sent', $this->inTenant(fn () => CampaignContact::where('campaign_id', $only)->where('contact_id', $asha->id)->value('status')));
        $this->assertFalse($this->inTenant(fn () => $ravi->fresh()->email_opted_out));
    }

    public function test_the_team_can_see_and_switch_the_email_opt_out_on_the_contact(): void
    {
        $c = $this->inTenant(fn () => Contact::create(['name' => 'Asha', 'wa_id' => '919800000001', 'email' => 'asha@customer.test']));
        $this->api()->getJson("/api/v1/contacts/{$c->id}")->assertOk()->assertJsonPath('data.email_opted_out', false);

        $this->api()->patchJson("/api/v1/contacts/{$c->id}", ['email_opted_out' => true])->assertOk()->assertJsonPath('data.email_opted_out', true)
            ->assertJsonPath('data.allow_campaign', true);
        $this->assertNotNull($this->inTenant(fn () => $c->fresh()->email_opted_out_at));
        $this->api()->patchJson("/api/v1/contacts/{$c->id}", ['email_opted_out' => false])->assertOk()->assertJsonPath('data.email_opted_out', false);
        $this->assertNull($this->inTenant(fn () => $c->fresh()->email_opted_out_at));
        $this->api()->patchJson("/api/v1/contacts/{$c->id}", ['email_opted_out' => 'maybe'])->assertStatus(422)->assertJsonValidationErrors('email_opted_out');
        $this->api()->getJson('/api/v1/contacts?email_opted_out=false')->assertOk()->assertJsonPath('pagination.total', 1);
    }

    // ── 2. Editing a contact's number ─────────────────────────────────────────

    public function test_a_number_is_normalised_and_a_number_used_by_another_contact_is_refused(): void
    {
        [$asha] = $this->inTenant(fn () => [
            Contact::create(['name' => 'Asha', 'email' => 'asha@customer.test']),
            Contact::create(['name' => 'Ravi Kumar', 'wa_id' => '919800000002', 'country_code' => '91', 'phone' => '9800000002']),
        ]);

        // An email-only contact gets a number; spaces and dashes are dropped.
        $this->api()->patchJson("/api/v1/contacts/{$asha->id}", ['country_code' => '91', 'contact_no' => '98000-00001 '])->assertOk()
            ->assertJsonPath('data.wa_id', '919800000001')->assertJsonPath('data.phone', '+919800000001');
        $this->api()->patchJson("/api/v1/contacts/{$asha->id}", ['country_code' => '91', 'contact_no' => '12'])->assertStatus(422)->assertJsonValidationErrors('contact_no');

        $res = $this->api()->patchJson("/api/v1/contacts/{$asha->id}", ['country_code' => '91', 'contact_no' => '9800000002'])->assertStatus(422);
        $this->assertStringContainsString('Ravi Kumar', $res->json('errors.contact_no.0'));
        $this->assertSame('919800000001', $this->inTenant(fn () => $asha->fresh()->wa_id));

        // Another workspace's contact can't be edited, and its numbers don't count as duplicates here.
        $other = User::create(['name' => 'Other', 'email' => 'other@example.com', 'password' => 'Password123', 'is_email_verified' => true]);
        $biz = Business::create(['name' => 'Other Biz', 'owner_user_id' => $other->id, 'timezone' => 'Asia/Kolkata']);
        $theirs = Tenant::run($biz->id, fn () => Contact::create(['name' => 'Theirs', 'wa_id' => '919800000009']));
        $this->api()->patchJson("/api/v1/contacts/{$theirs->id}", ['contact_no' => '9800000003', 'country_code' => '91'])->assertNotFound();
        $this->api()->patchJson("/api/v1/contacts/{$asha->id}", ['country_code' => '91', 'contact_no' => '9800000009'])->assertOk();
    }

    public function test_changing_the_number_of_a_contact_with_whatsapp_chats_needs_a_confirmation(): void
    {
        $this->webhook($this->inboundPayload('919800000001', 'wamid.IN1', ['type' => 'text', 'text' => ['body' => 'Hi']]))->assertOk();
        [$contact, $chat] = $this->inTenant(fn () => [$c = Contact::where('wa_id', '919800000001')->firstOrFail(), Conversation::where('contact_id', $c->id)->firstOrFail()]);
        $this->assertTrue($chat->window_expires_at->isFuture());

        $this->api()->patchJson("/api/v1/contacts/{$contact->id}", ['country_code' => '91', 'contact_no' => '9800000005'])
            ->assertStatus(422)->assertJsonValidationErrors('confirm_number_change');
        $this->assertSame('919800000001', $this->inTenant(fn () => $contact->fresh()->wa_id));

        // Other fields save without the confirmation when the number is unchanged.
        $this->api()->patchJson("/api/v1/contacts/{$contact->id}", ['name' => 'Asha', 'country_code' => '91', 'contact_no' => '9800000001'])->assertOk();

        $this->api()->patchJson("/api/v1/contacts/{$contact->id}", ['country_code' => '91', 'contact_no' => '9800000005', 'confirm_number_change' => true])
            ->assertOk()->assertJsonPath('data.wa_id', '919800000005');
        $chat = $this->inTenant(fn () => $chat->fresh());
        $this->assertFalse($chat->window_expires_at->isFuture(), 'the new number has not written yet: the 24-hour window is closed');
        $this->assertSame(1, $this->inTenant(fn () => Message::where('conversation_id', $chat->id)->where('direction', 'inbound')->count()), 'the history stays in the chat');

        // Replies now go to the new number (a template, since the window is closed).
        $this->api()->postJson("/api/v1/conversations/{$chat->id}/messages", ['type' => 'text', 'text' => 'Hello', 'client_message_id' => 'x1'])
            ->assertStatus(400)->assertJsonPath('message', fn ($m) => str_contains($m, '24-hour'));
    }

    public function test_members_who_see_masked_numbers_cannot_change_a_number(): void
    {
        $this->business->update(['phone_masking_enabled' => true]);
        $c = $this->inTenant(fn () => Contact::create(['name' => 'Asha', 'wa_id' => '919800000001', 'country_code' => '91', 'phone' => '9800000001']));
        $operator = $this->member(['operator']);

        $this->as($operator)->patchJson("/api/v1/contacts/{$c->id}", ['country_code' => '91', 'contact_no' => '9800000007'])
            ->assertStatus(422)->assertJsonValidationErrors('contact_no');
        $this->as($operator)->patchJson("/api/v1/contacts/{$c->id}", ['name' => 'Asha R'])->assertOk();
        $this->assertSame('919800000001', $this->inTenant(fn () => $c->fresh()->wa_id));
        // The owner sees full numbers and can.
        $this->as($this->token)->patchJson("/api/v1/contacts/{$c->id}", ['country_code' => '91', 'contact_no' => '9800000007'])->assertOk();
    }

    // ── 3. Inbox: channel tabs and paging ─────────────────────────────────────

    private function chat(string $name, string $channel, ?ChannelConnection $via = null, int $minutesAgo = 0): Conversation
    {
        return $this->inTenant(function () use ($name, $channel, $via, $minutesAgo) {
            $contact = Contact::create(['name' => $name, 'wa_id' => $channel === 'whatsapp' ? '9198'.random_int(10000000, 99999999) : null]);
            if ($via) {
                ChannelIdentity::create(['channel_connection_id' => $via->id, 'contact_id' => $contact->id, 'external_id' => (string) random_int(1000, 9999999), 'last_seen_at' => now()]);
            }

            return Conversation::create(['contact_id' => $contact->id, 'channel' => $channel, 'status' => 'open', 'last_message_at' => now()->subMinutes($minutesAgo),
                'last_inbound_at' => now(), 'window_expires_at' => now()->addDay(), 'unread_count' => 1, 'is_bot_active' => false]);
        });
    }

    public function test_the_channel_tabs_list_only_channels_the_member_may_work_on_and_filter_the_list(): void
    {
        $telegram = $this->inTenant(fn () => ChannelConnection::create(['type' => 'telegram', 'name' => 'Shop bot', 'external_id' => '111',
            'credentials' => ['bot_token' => '123456789:AAEabcdefghijklmnopqrstuvwxyz012345'], 'status' => 'connected']));
        $sms = $this->smsChannel();
        $this->chat('Wanda', 'whatsapp');
        $this->chat('Tara', 'telegram', $telegram);
        $this->chat('Sam', 'sms', $sms);

        $summary = $this->api()->getJson('/api/v1/conversations/summary')->assertOk()->json('data');
        $this->assertSame(['whatsapp', 'telegram', 'sms'], $summary['channel_tabs']);
        $this->assertSame(1, $summary['channels']['telegram']['unread']);
        $this->assertSame(['Tara'], array_map(fn ($c) => $c['contact']['name'], $this->api()->getJson('/api/v1/conversations?status=open&channel=telegram')->json('data')));

        // Limited to the Telegram bot: one tab, and other channels' chats can't be listed by filtering.
        $limited = $this->as($this->member(['operator'], [$telegram->id]));
        $this->assertSame(['telegram'], $limited->getJson('/api/v1/conversations/summary')->json('data.channel_tabs'));
        $this->assertSame([], $limited->getJson('/api/v1/conversations?channel=sms')->assertOk()->json('data'));
        $this->as($this->token)->getJson('/api/v1/conversations?channel=fax')->assertStatus(422)->assertJsonValidationErrors('channel');
    }

    public function test_the_inbox_pages_through_every_chat_with_a_cursor_without_repeats(): void
    {
        $ids = [];
        for ($i = 0; $i < 130; $i++) {
            $ids[] = $this->chat('Person '.$i, 'whatsapp', null, $i % 65)->id; // pairs share a last_message_at
        }
        $pinned = $ids[129];
        $this->inTenant(fn () => ConversationPin::create(['conversation_id' => $pinned, 'user_id' => $this->owner->id, 'pinned_at' => now()]));

        $first = $this->api()->getJson('/api/v1/conversations?per_page=50')->assertOk();
        $this->assertSame(130, $first->json('pagination.total'));
        $this->assertSame($pinned, $first->json('data.0.id'), 'pinned chats come first');
        $seen = array_column($first->json('data'), 'id');
        $cursor = $first->json('pagination.next_cursor');
        $this->assertNotEmpty($cursor);

        // A chat already listed gets a new message between pages: it is not listed again further down.
        $this->inTenant(fn () => Conversation::whereKey($seen[10])->update(['last_message_at' => now()->addMinute()]));
        $pages = 1;
        while ($cursor) {
            $page = $this->api()->getJson('/api/v1/conversations?per_page=50&cursor='.urlencode($cursor))->assertOk();
            $seen = array_merge($seen, array_column($page->json('data'), 'id'));
            $cursor = $page->json('pagination.next_cursor');
            $pages++;
        }
        $this->assertSame(3, $pages);
        $this->assertCount(count(array_unique($seen)), $seen, 'no chat is listed twice');
        $this->assertEqualsCanonicalizing($ids, array_unique($seen), 'more than 100 chats can be reached');

        // Filters apply on every page, and a bad cursor is refused.
        $tg = $this->inTenant(fn () => ChannelConnection::create(['type' => 'telegram', 'name' => 'Bot', 'external_id' => '1', 'credentials' => ['bot_token' => '123456789:AAEabcdefghijklmnopqrstuvwxyz012345'], 'status' => 'connected']));
        $this->chat('Tara', 'telegram', $tg);
        $tgFirst = $this->api()->getJson('/api/v1/conversations?per_page=1&channel=whatsapp')->json('pagination.next_cursor');
        $this->assertNotContains('telegram', array_column($this->api()->getJson('/api/v1/conversations?per_page=100&channel=whatsapp&cursor='.urlencode($tgFirst))->json('data'), 'channel'));
        $this->api()->getJson('/api/v1/conversations?cursor=not-a-cursor')->assertStatus(422)->assertJsonValidationErrors('cursor');
    }

    // ── 4. Invoice as PDF ─────────────────────────────────────────────────────

    private function payment(string $status = 'paid', ?string $businessId = null): SubscriptionPayment
    {
        return Tenant::run($businessId ?? $this->business->id, function () use ($status) {
            $sub = Subscription::create(['plan_name' => 'growth', 'billing_cycle' => 'monthly', 'status' => 'active']);

            return SubscriptionPayment::create(['subscription_id' => $sub->id, 'amount' => 118000, 'currency' => 'INR', 'status' => $status, 'payment_date' => now()]);
        });
    }

    public function test_an_invoice_downloads_as_a_pdf_with_the_billing_details_and_totals(): void
    {
        $this->api()->putJson('/api/v1/billing/details', ['company_name' => 'Acme Traders', 'address_line1' => '1 Road', 'city' => 'Pune', 'zip' => '411001',
            'state' => 'MH', 'country' => 'India', 'tax_id' => '27ABCDE1234F1Z5', 'billing_email' => 'accounts@acme.test'])->assertOk();
        $p = $this->payment();
        $number = $this->api()->getJson("/api/v1/subscriptions/payments/{$p->id}/invoice")->json('data.invoice_number');

        $res = $this->api()->get("/api/v1/subscriptions/payments/{$p->id}/invoice?format=pdf")->assertOk();
        $this->assertSame('application/pdf', $res->headers->get('Content-Type'));
        $this->assertStringContainsString('attachment; filename="'.$number.'.pdf"', (string) $res->headers->get('Content-Disposition'));
        $pdf = $res->getContent();
        $this->assertStringStartsWith('%PDF-', $pdf);

        $text = (new Parser)->parseContent($pdf)->getText();
        foreach ([$number, 'Acme Traders', '27ABCDE1234F1Z5', 'accounts@acme.test', 'INR 1,180.00', 'Total'] as $expected) {
            $this->assertStringContainsString($expected, $text);
        }
    }

    public function test_invoice_pdfs_are_for_billing_managers_of_the_workspace_and_paid_payments_only(): void
    {
        $p = $this->payment();
        $this->as($this->member(['operator']))->get("/api/v1/subscriptions/payments/{$p->id}/invoice?format=pdf", ['Accept' => 'application/json'])->assertForbidden();
        $this->as($this->member(['billing_manager']))->get("/api/v1/subscriptions/payments/{$p->id}/invoice?format=pdf")->assertOk();

        $failed = $this->payment('failed');
        $this->as($this->token)->getJson("/api/v1/subscriptions/payments/{$failed->id}/invoice?format=pdf")->assertStatus(422);

        $other = User::create(['name' => 'Other', 'email' => 'other@example.com', 'password' => 'Password123', 'is_email_verified' => true]);
        $biz = Business::create(['name' => 'Other Biz', 'owner_user_id' => $other->id, 'timezone' => 'Asia/Kolkata']);
        $theirs = $this->payment('paid', $biz->id);
        $this->as($this->token)->getJson("/api/v1/subscriptions/payments/{$theirs->id}/invoice?format=pdf")->assertNotFound();
    }
}

class InboxBillingMailbox implements MailboxClient
{
    public function check(EmailAccount $account): void {}

    public function fetch(EmailAccount $account, ?int $afterUid, \DateTimeInterface $since, int $limit): array
    {
        return ['uidvalidity' => 1, 'messages' => []];
    }
}

class InboxBillingTransport implements MailTransport
{
    /** @var Email[] */
    public array $sent = [];

    public function check(EmailAccount $account): void {}

    public function send(EmailAccount $account, Email $email): void
    {
        $this->sent[] = $email;
    }
}
