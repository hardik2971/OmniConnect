<?php

namespace Tests\Feature\Growth;

use App\Models\CannedResponse;
use App\Services\Inbox\CannedAutoReplyService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/** Quick replies carrying one file: upload and validation, keep/replace/remove, automatic replies and tenant isolation. */
class CannedAttachmentsTest extends GrowthTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        $this->createTenant();
    }

    private function upload(string $name, string $mime, int $kb = 50, ?string $token = null): string
    {
        return $this->post('/api/v1/uploads', ['file' => UploadedFile::fake()->create($name, $kb, $mime), 'folder' => 'canned'], $this->authHeaders($token))
            ->assertCreated()->json('data.id');
    }

    private function reply(array $attrs = []): array
    {
        return $this->postJson('/api/v1/canned-responses', $attrs + ['title' => 'Menu', 'body' => 'Here is our menu, {{first_name}}.'], $this->authHeaders())
            ->assertCreated()->json('data');
    }

    public function test_a_reply_carries_one_file_that_can_be_kept_replaced_and_removed(): void
    {
        $pdf = $this->upload('menu.pdf', 'application/pdf');
        $reply = $this->reply(['media_id' => $pdf]);
        $this->assertSame($pdf, $reply['media_id']);
        $this->assertSame('document', $reply['media']['media_type']);
        $this->assertSame('menu.pdf', $reply['media']['file_name']);
        $this->assertNotEmpty($reply['media']['url']);

        // Listed with its file.
        $this->getJson('/api/v1/canned-responses', $this->authHeaders())->assertOk()->assertJsonPath('data.0.media.id', $pdf);

        // Leaving media_id out keeps the file.
        $this->patchJson("/api/v1/canned-responses/{$reply['id']}", ['body' => 'New text'], $this->authHeaders())
            ->assertOk()->assertJsonPath('data.media.id', $pdf);

        // Replaced by a picture.
        $photo = $this->upload('dish.jpg', 'image/jpeg');
        $this->patchJson("/api/v1/canned-responses/{$reply['id']}", ['media_id' => $photo], $this->authHeaders())
            ->assertOk()->assertJsonPath('data.media.media_type', 'image');

        // null removes it.
        $this->patchJson("/api/v1/canned-responses/{$reply['id']}", ['media_id' => null], $this->authHeaders())
            ->assertOk()->assertJsonPath('data.media', null)->assertJsonPath('data.media_id', null);

        // Replies without a file keep working as before.
        $this->postJson('/api/v1/canned-responses', ['title' => 'Thanks', 'body' => 'Thank you!'], $this->authHeaders())
            ->assertCreated()->assertJsonPath('data.media', null);
    }

    public function test_only_images_videos_and_documents_within_whatsapp_limits_are_accepted(): void
    {
        $video = $this->upload('tour.mp4', 'video/mp4');
        $this->reply(['title' => 'Tour', 'media_id' => $video]);

        // Too big for WhatsApp: refused at upload.
        $this->post('/api/v1/uploads', ['file' => UploadedFile::fake()->create('big.jpg', 6 * 1024, 'image/jpeg')], $this->authHeaders())
            ->assertStatus(422)->assertJsonValidationErrors('file');

        // Voice notes and stickers can't be a quick reply's file.
        foreach ([['voice.mp3', 'audio/mpeg'], ['sticker.webp', 'image/webp']] as $i => [$name, $mime]) {
            $id = $this->upload($name, $mime, 20);
            $this->postJson('/api/v1/canned-responses', ['title' => "Bad {$i}", 'body' => 'x', 'media_id' => $id], $this->authHeaders())
                ->assertStatus(422)->assertJsonValidationErrors('media_id');
        }

        $this->postJson('/api/v1/canned-responses', ['title' => 'Missing', 'body' => 'x', 'media_id' => '0f0f0f0f-0000-4000-8000-000000000000'], $this->authHeaders())
            ->assertStatus(422)->assertJsonValidationErrors('media_id');
    }

    public function test_another_workspace_cannot_use_or_see_the_file(): void
    {
        $theirs = $this->upload('secret.pdf', 'application/pdf');
        $mine = $this->reply(['media_id' => $theirs]);
        $firstToken = $this->token;

        $this->app['auth']->forgetGuards();
        $this->createTenant();
        $this->postJson('/api/v1/canned-responses', ['title' => 'Steal', 'body' => 'x', 'media_id' => $theirs], $this->authHeaders())
            ->assertStatus(422)->assertJsonValidationErrors('media_id');
        $this->getJson("/api/v1/canned-responses/{$mine['id']}", $this->authHeaders())->assertNotFound();
        $this->getJson('/api/v1/canned-responses', $this->authHeaders())->assertOk()->assertJsonCount(0, 'data');
        $this->app['auth']->forgetGuards();

        $this->getJson("/api/v1/canned-responses/{$mine['id']}", $this->authHeaders($firstToken))->assertOk()->assertJsonPath('data.media.id', $theirs);
    }

    public function test_automatic_reply_sends_the_file_with_the_text_as_caption(): void
    {
        $this->business->forceFill(['trial_ends_at' => now()->addDays(7)])->save();
        $photo = $this->upload('menu.jpg', 'image/jpeg');
        $this->reply(['media_id' => $photo, 'auto_reply' => true, 'trigger_keywords' => ['menu']]);
        $message = $this->makeInbound($this->makeContact('919800000002', ['name' => 'Ravi Kumar']), 'send the menu please');

        $this->assertTrue(app(CannedAutoReplyService::class)->handle($message));
        $sends = array_values(array_filter(self::$sent, fn ($s) => str_starts_with($s[0], 'out.')));
        $this->assertCount(1, $sends);
        $this->assertSame(['out.sendMedia', $message->conversation_id, 'image', 'Here is our menu, Ravi.', 'bot'], $sends[0]);
        $this->assertSame($photo, $this->inTenant(fn () => $message->conversation->messages()->where('direction', 'outbound')->value('media_id')));
    }

    public function test_automatic_reply_with_long_text_sends_the_file_then_the_text(): void
    {
        $this->business->forceFill(['trial_ends_at' => now()->addDays(7)])->save();
        $pdf = $this->upload('terms.pdf', 'application/pdf');
        $long = str_repeat('Our terms apply. ', 80); // over WhatsApp's 1024 caption limit
        $this->reply(['title' => 'Terms', 'body' => $long, 'media_id' => $pdf, 'auto_reply' => true, 'trigger_keywords' => ['terms']]);
        $message = $this->makeInbound($this->makeContact(), 'terms?');

        $this->assertTrue(app(CannedAutoReplyService::class)->handle($message));
        $sends = array_values(array_filter(self::$sent, fn ($s) => str_starts_with($s[0], 'out.')));
        $this->assertSame(['out.sendMedia', 'document', null], [$sends[0][0], $sends[0][2], $sends[0][3]]);
        $this->assertSame(['out.sendText', trim($long)], [$sends[1][0], $sends[1][2]]);
        $this->assertSame(1, $this->inTenant(fn () => CannedResponse::query()->where('title', 'Terms')->value('usage_count')));
    }
}
