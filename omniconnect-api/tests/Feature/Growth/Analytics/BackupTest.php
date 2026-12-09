<?php

namespace Tests\Feature\Growth\Analytics;

use App\Mail\Reports\ChatExportMail;
use App\Models\Message;
use App\Models\Tag;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Growth\GrowthTestCase;

class BackupTest extends GrowthTestCase
{
    use AnalyticsTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootAnalytics();
        Storage::fake('local');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function exportZip(array $body = []): string
    {
        $res = $this->post('/api/v1/backups/export', $body, $this->authHeaders())->assertOk();
        $this->assertStringStartsWith('whatsapp_backup_', $res->headers->get('X-Filename'));
        $file = $res->baseResponse->getFile();
        $copy = tempnam(sys_get_temp_dir(), 'bk').'.zip';
        copy($file->getPathname(), $copy);

        return $copy;
    }

    public function test_export_import_round_trip(): void
    {
        Mail::fake();
        $s = $this->seedInbox();
        $tag = $this->inTenant(fn () => Tag::create(['name' => 'VIP']));
        DB::table('conversation_tag')->insert(['conversation_id' => $s['c1']->id, 'tag_id' => $tag->id]);
        $messageCount = DB::table('messages')->count();

        $zip = $this->exportZip(['email' => 'owner@example.com']);
        Mail::assertQueued(ChatExportMail::class, fn ($m) => $m->hasTo('owner@example.com'));

        // Encrypted: no plaintext message content inside the archive.
        $za = new \ZipArchive;
        $za->open($zip);
        $this->assertNotFalse($za->getFromName('metadata.encrypted'));
        $this->assertSame(5, $za->numFiles); // metadata + 4 conversations
        $za->close();

        // Lose data, then restore with replace mode.
        DB::table('messages')->delete();
        DB::table('conversations')->where('id', $s['c1']->id)->delete();
        $res = $this->post('/api/v1/backups/import', [
            'file' => new UploadedFile($zip, 'backup.zip', 'application/zip', null, true), 'mode' => 'replace',
        ], $this->authHeaders())->assertOk();
        $this->assertSame(4, $res->json('data.imported.conversations'));
        $this->assertSame($messageCount, $res->json('data.imported.messages'));
        $this->assertSame($messageCount, DB::table('messages')->count());
        $this->assertTrue(DB::table('conversation_tag')->where('conversation_id', $s['c1']->id)->where('tag_id', $tag->id)->exists());
        $restored = DB::table('conversations')->find($s['c1']->id);
        $this->assertSame($s['op1']->id, $restored->assignee_id);

        // Merge mode skips what already exists.
        $res = $this->post('/api/v1/backups/import', [
            'file' => new UploadedFile($zip, 'backup.zip', 'application/zip', null, true),
        ], $this->authHeaders())->assertOk();
        $this->assertSame($messageCount, $res->json('data.skipped.messages'));
        $this->assertSame(0, $res->json('data.imported.messages'));

        // Another business cannot import it.
        $this->app['auth']->forgetGuards();
        $this->createTenant(['owner']);
        $this->post('/api/v1/backups/import', [
            'file' => new UploadedFile($zip, 'backup.zip', 'application/zip', null, true),
        ], $this->authHeaders())->assertStatus(400)->assertJsonPath('success', false);
    }

    public function test_backups_are_admin_only(): void
    {
        [, , $token] = $this->createTenant(['dashboard_viewer']);
        $this->postJson('/api/v1/backups/export', [], $this->authHeaders($token))->assertStatus(403);
    }

    public function test_import_chat_from_messages_and_txt(): void
    {
        $contact = $this->makeContact('919812345678');
        $payload = [
            'country_code' => '+91', 'contact_no' => '9812345678', 'contact_name' => 'Ravi', 'self_participant' => 'My Shop',
            'date_from' => '2026-06-01', 'date_to' => '2026-06-10',
            'messages' => [
                ['timestamp' => '2026-06-05T10:00:00+05:30', 'date' => '2026-06-05', 'sender' => 'Ravi', 'text' => 'Hi'],
                ['timestamp' => '2026-06-05T10:01:00+05:30', 'date' => '2026-06-05', 'sender' => 'My Shop', 'text' => 'Hello!'],
                ['timestamp' => '2026-06-05T10:01:00+05:30', 'date' => '2026-06-05', 'sender' => 'My Shop', 'text' => 'Hello!'],
                ['timestamp' => '2026-03-01T10:00:00+05:30', 'date' => '2026-03-01', 'sender' => 'Ravi', 'text' => 'old'],
            ],
        ];
        $res = $this->postJson('/api/v1/backups/import-chat', $payload, $this->authHeaders())->assertOk();
        $this->assertSame(2, $res->json('data.imported.messages'));
        $this->assertSame(1, $res->json('data.skipped.duplicates'));
        $convId = $res->json('data.conversation_id');
        $this->assertSame($contact->id, $res->json('data.contact_id'));
        $this->assertSame(1, Message::withoutGlobalScopes()->where('conversation_id', $convId)->where('direction', 'outbound')->count());

        // Re-import is idempotent.
        $this->postJson('/api/v1/backups/import-chat', $payload, $this->authHeaders())->assertOk()->assertJsonPath('data.imported.messages', 0);

        // Raw WhatsApp .txt export (Android, day-first).
        $txt = "07/06/2026, 9:15 pm - Ravi: Is the order shipped?\n07/06/2026, 9:16 pm - My Shop: Yes, today.\nTracking follows\n"
            ."07/06/2026, 9:17 pm - Messages and calls are end-to-end encrypted.\n";
        $file = UploadedFile::fake()->createWithContent('WhatsApp Chat with Ravi.txt', $txt);
        $res = $this->post('/api/v1/backups/import-chat', [
            'country_code' => '91', 'contact_no' => '9812345678', 'self_participant' => 'My Shop',
            'date_from' => '2026-06-01', 'date_to' => '2026-06-10', 'file' => $file,
        ], $this->authHeaders())->assertOk();
        $this->assertSame(2, $res->json('data.imported.messages'));
        $this->assertTrue(Message::withoutGlobalScopes()->where('text', "Yes, today.\nTracking follows")->exists());

        // Unknown contact / out-of-window range are client errors.
        $this->postJson('/api/v1/backups/import-chat', array_merge($payload, ['contact_no' => '9000000000']), $this->authHeaders())->assertStatus(400);
        $this->postJson('/api/v1/backups/import-chat', array_merge($payload, ['date_from' => '2025-01-01']), $this->authHeaders())->assertStatus(400);
    }

    /** Settings › Backups: the front posts {modules: [...]}; only the chosen modules are exported and restored. */
    public function test_export_honours_selected_modules_and_restores_them(): void
    {
        $this->seedInbox();
        $contact = $this->makeContact('919811111111', ['name' => 'Module Contact']);
        $tag = $this->inTenant(fn () => Tag::create(['name' => 'Wholesale']));
        DB::table('contact_tag')->insert(['contact_id' => $contact->id, 'tag_id' => $tag->id]);
        DB::table('canned_responses')->insert(['id' => (string) \Illuminate\Support\Str::uuid(), 'business_id' => $this->business->id,
            'title' => 'Greeting', 'body' => 'Hello there!', 'created_at' => now(), 'updated_at' => now()]);
        $conversations = DB::table('conversations')->count();

        // Exact front payload.
        $zip = $this->exportZip(['modules' => ['contacts', 'tags', 'canned_responses']]);
        $za = new \ZipArchive;
        $za->open($zip);
        $names = [];
        for ($i = 0; $i < $za->numFiles; $i++) {
            $names[] = $za->getNameIndex($i);
        }
        $za->close();
        sort($names);
        $this->assertSame(['metadata.encrypted', 'modules/canned_responses.encrypted', 'modules/contacts.encrypted', 'modules/tags.encrypted'], $names);

        // Lose the records, then restore (merge).
        DB::table('contact_tag')->delete();
        DB::table('conversation_tag')->delete();
        DB::table('canned_responses')->delete();
        DB::table('tags')->where('id', $tag->id)->delete();
        DB::table('contacts')->where('id', $contact->id)->delete();

        $res = $this->post('/api/v1/backups/import', [
            'file' => new UploadedFile($zip, 'backup.zip', 'application/zip', null, true), 'mode' => 'merge',
        ], $this->authHeaders())->assertOk();
        $this->assertSame(1, $res->json('data.imported.tags'));
        $this->assertSame(1, $res->json('data.imported.contacts'));
        $this->assertSame(1, $res->json('data.imported.canned_responses'));
        $this->assertSame(0, $res->json('data.imported.conversations'));
        $this->assertSame('Hello there!', DB::table('canned_responses')->where('title', 'Greeting')->value('body'));
        $this->assertSame('Module Contact', DB::table('contacts')->where('id', $contact->id)->value('name'));
        $restoredTag = DB::table('tags')->where('business_id', $this->business->id)->where('name', 'Wholesale')->value('id');
        $this->assertNotNull($restoredTag);
        $this->assertTrue(DB::table('contact_tag')->where('contact_id', $contact->id)->where('tag_id', $restoredTag)->exists());

        // Replace mode with a records-only backup overwrites matches and never wipes conversations.
        DB::table('canned_responses')->update(['body' => 'changed']);
        $this->post('/api/v1/backups/import', [
            'file' => new UploadedFile($zip, 'backup.zip', 'application/zip', null, true), 'mode' => 'replace',
        ], $this->authHeaders())->assertOk();
        $this->assertSame($conversations, DB::table('conversations')->count());
        $this->assertSame('Hello there!', DB::table('canned_responses')->where('title', 'Greeting')->value('body'));

        // Merge again: everything already there is skipped.
        $res = $this->post('/api/v1/backups/import', [
            'file' => new UploadedFile($zip, 'backup.zip', 'application/zip', null, true),
        ], $this->authHeaders())->assertOk();
        $this->assertSame(1, $res->json('data.skipped.canned_responses'));
        $this->assertSame(0, $res->json('data.imported.canned_responses'));

        // Unknown module is rejected; restore only accepts .zip.
        $this->postJson('/api/v1/backups/export', ['modules' => ['bogus']], $this->authHeaders())->assertStatus(422);
        $this->post('/api/v1/backups/import', [
            'file' => UploadedFile::fake()->createWithContent('backup.json', '{}'), 'mode' => 'merge',
        ], $this->authHeaders())->assertStatus(400);
    }

    /** Settings › Backups › Import a WhatsApp chat: exact multipart fields the front sends. */
    public function test_import_chat_with_front_payload(): void
    {
        $contact = $this->makeContact('919812345678', ['name' => 'Ravi']);
        $txt = "05/06/2026, 9:15 pm - Ravi: Hello\n05/06/2026, 9:16 pm - My Shop: Hi Ravi\n";
        $res = $this->post('/api/v1/backups/import-chat', [
            'file' => UploadedFile::fake()->createWithContent('WhatsApp Chat with Ravi.txt', $txt),
            'country_code' => '91',
            'contact_no' => '9812345678',
            'contact_name' => 'Ravi',
            'self_participant' => 'My Shop',
            'date_from' => '2026-04-10',
            'date_to' => '2026-06-10',
            'date_order' => 'auto',
        ], $this->authHeaders())->assertOk();
        $res->assertJsonPath('data.imported.messages', 2)->assertJsonPath('data.skipped.duplicates', 0)->assertJsonPath('data.contact_id', $contact->id);
        $this->assertSame(1, Message::withoutGlobalScopes()->where('conversation_id', $res->json('data.conversation_id'))->where('direction', 'outbound')->count());
    }
}
