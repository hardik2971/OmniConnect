<?php

namespace Tests\Feature\Growth\Campaigns;

use App\Models\MessageTemplate;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Growth\GrowthTestCase;

/** Carousel templates: what may be saved, what Meta receives for review, and what is sent to customers. */
class CarouselTemplateTest extends GrowthTestCase
{
    private function card(string $text = 'Red shoes, size {{1}}', array $extra = [], string $format = 'IMAGE'): array
    {
        return ['components' => [
            ['type' => 'HEADER', 'format' => $format] + $extra,
            ['type' => 'BODY', 'text' => $text, 'example' => ['body_text' => [['42']]]],
            ['type' => 'BUTTONS', 'buttons' => [
                ['type' => 'QUICK_REPLY', 'text' => 'I want it'],
                ['type' => 'URL', 'text' => 'See it', 'url' => 'https://shop.test/{{1}}', 'example' => ['https://shop.test/red']],
            ]],
        ]];
    }

    private function save(array $cards, array $extra = [], array $more = []): TestResponse
    {
        return $this->postJson('/api/v1/message-templates', $extra + [
            'name' => 'new_shoes', 'language' => 'en', 'category' => 'MARKETING', 'submit' => false,
            'components' => [['type' => 'BODY', 'text' => 'Hi {{1}}, new in:', 'example' => ['body_text' => [['Asha']]]], ['type' => 'CAROUSEL', 'cards' => $cards], ...$more],
        ], $this->authHeaders());
    }

    public function test_cards_must_be_complete_and_alike(): void
    {
        $this->createTenant();
        $one = $this->card();
        $refuse = fn (string $message, ...$args) => $this->assertStringContainsString($message, json_encode($this->save(...$args)->assertStatus(422)->json('errors'), JSON_UNESCAPED_SLASHES));
        $refuse('2 to 10 cards', [$one]);
        $refuse('2 to 10 cards', array_fill(0, 11, $one));
        $refuse('differs from card 1', [$one, $this->card('Film', [], 'VIDEO')]);
        $refuse('differs from card 1', [$one, $this->card('')]);
        $refuse('at most 160', [$one, $this->card(str_repeat('a', 161))]);
        $noButtons = $one;
        $noButtons['components'][2]['buttons'] = [];
        $refuse('1 or 2 buttons', [$one, $noButtons]);
        $refuse('picture or a video', [$one, $this->card('x', [], 'TEXT')]);
        $refuse('remove the header, footer and buttons', [$one, $one], [], [['type' => 'FOOTER', 'text' => 'Bye']]);

        $this->save([$one, $one])->assertCreated()->assertJsonPath('data.status', 'DRAFT')->assertJsonPath('data.components.1.cards.1.components.0.format', 'IMAGE');
    }

    public function test_button_caps_on_a_plain_template(): void
    {
        $this->createTenant();
        $send = fn (array $buttons) => $this->postJson('/api/v1/message-templates', ['name' => 'plain', 'language' => 'en', 'category' => 'MARKETING', 'submit' => false,
            'components' => [['type' => 'BODY', 'text' => 'Hi there'], ['type' => 'BUTTONS', 'buttons' => $buttons]]], $this->authHeaders());
        $url = ['type' => 'URL', 'text' => 'Go', 'url' => 'https://shop.test'];
        $call = ['type' => 'PHONE_NUMBER', 'text' => 'Call', 'phone_number' => '+14155550100'];
        $send([$url, $url, $url])->assertStatus(422);
        $send([$call, $call])->assertStatus(422);
        $send([$url, $url, $call])->assertCreated();
    }

    public function test_review_gets_the_chosen_files_and_never_our_links(): void
    {
        Storage::fake('public', ['url' => 'https://api.test/storage']);
        config(['services.meta.app_id' => '4242']);
        $this->createTenant();
        $this->save([$this->card(), $this->card()], ['submit' => true])->assertStatus(422)->assertJsonPath('errors.components.0', 'Card 1: add the picture.');

        $urls = [];
        foreach (['a', 'b'] as $n) {
            $urls[] = $this->postJson('/api/v1/uploads', ['file' => UploadedFile::fake()->image("$n.png", 40, 40), 'folder' => 'templates'], $this->authHeaders())->assertCreated()->json('data.url');
        }
        // The upload session is opened through graph(), the bytes go out over plain HTTP.
        foreach (Storage::disk('public')->allFiles() as $path) {
            $query = http_build_query(['file_length' => Storage::disk('public')->size($path), 'file_type' => 'image/png']);
            self::$graphResponses["4242/uploads?$query"] = ['id' => 'upload:1'];
        }
        self::$graphResponses['9876543210/message_templates'] = ['id' => 'TPL1', 'status' => 'PENDING'];
        $n = 0;
        Http::fake(function () use (&$n) {
            return Http::response(['h' => 'handle-'.(++$n)]);
        });

        $saved = $this->save([$this->card('One {{1}}', ['media_url' => $urls[0]]), $this->card('Two {{1}}', ['media_url' => $urls[1]])], ['submit' => true])
            ->assertCreated()->assertJsonPath('data.status', 'PENDING')->json('data');
        $payload = collect(self::$sent)->first(fn ($s) => $s[0] === 'wa.graph' && $s[2] === '9876543210/message_templates')[3];
        $this->assertStringNotContainsString('media_url', json_encode($payload));
        $headers = array_map(fn ($c) => $c['components'][0], $payload['components'][1]['cards']);
        $this->assertSame([['handle-1'], ['handle-2']], array_column(array_column($headers, 'example'), 'header_handle'));
        $this->assertSame($urls[1], $saved['components'][1]['cards'][1]['components'][0]['media_url']);

        // Meta's copy comes back without our links: they must survive the sync.
        self::$graphResponses['9876543210/message_templates'] = ['data' => [['id' => 'TPL1', 'name' => 'new_shoes', 'language' => 'en', 'status' => 'APPROVED', 'category' => 'MARKETING', 'components' => $payload['components']]]];
        $this->postJson('/api/v1/message-templates/sync', [], $this->authHeaders())->assertOk();
        $template = $this->inTenant(fn () => MessageTemplate::where('name', 'new_shoes')->firstOrFail());
        $this->assertSame('APPROVED', $template->status);

        $contact = $this->makeContact('919800000001', ['name' => 'Asha Rao']);
        $id = $this->postJson('/api/v1/campaigns', ['name' => 'Shoes', 'audience_type' => 'all_contacts', 'reach_method' => 'template', 'schedule_type' => 'now', 'message_template_id' => $template->id,
            'template_variables' => ['body' => ['{{contact.first_name}}'], 'cards' => [['body' => ['41'], 'buttons' => ['red']], ['body' => ['{{contact.first_name}}'], 'header' => 'https://cdn.test/other.png']]]],
            $this->authHeaders())->assertCreated()->json('data.id');
        $this->postJson("/api/v1/campaigns/{$id}/send-now", [], $this->authHeaders())->assertOk();
        $components = collect(self::$sent)->first(fn ($s) => $s[0] === 'out.sendTemplate')[3];
        $this->assertSame('Asha', $components[0]['parameters'][0]['text']);
        [$first, $second] = $components[1]['cards'];
        $this->assertSame($urls[0], $first['components'][0]['parameters'][0]['image']['link']);
        $this->assertSame('41', $first['components'][1]['parameters'][0]['text']);
        $this->assertSame('quick_reply', $first['components'][2]['sub_type']);
        $this->assertSame('red', $first['components'][3]['parameters'][0]['text']);
        $this->assertSame('https://cdn.test/other.png', $second['components'][0]['parameters'][0]['image']['link']);
        $this->assertSame('Asha', $second['components'][1]['parameters'][0]['text']);
        $this->assertSame('red', $second['components'][3]['parameters'][0]['text'], 'an empty link value falls back to the sample');
        $this->assertNotNull($contact);
    }
}
