<?php

namespace Tests\Feature\Growth\Automation;

use App\Models\AiChatbotLog;
use App\Models\KnowledgeSource;
use App\Models\Order;
use App\Models\Product;
use App\Services\AI\AiAgentService;
use App\Services\Knowledge\KnowledgeIndexer;
use App\Services\Rules\RuleEngine;
use App\Support\SafeUrlFetcher;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Growth\GrowthTestCase;

/** Several AI agents, the knowledge each one reads (files, pages, entries, live shop data) and their history. */
class AiChatbotsTest extends GrowthTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['services.anthropic.key' => 'test-key']);
        $this->createTenant();
    }

    private function bot(array $fields): array
    {
        return $this->postJson('/api/v1/ai/chatbots', $fields + ['name' => 'Sales'], $this->authHeaders())->assertCreated()->json('data');
    }

    private function base(string $name, array $entries = []): string
    {
        $id = $this->postJson('/api/v1/knowledge-bases', ['name' => $name], $this->authHeaders())->json('data.id');
        foreach ($entries as $q => $a) {
            $this->postJson("/api/v1/knowledge-bases/{$id}/entries", ['question' => $q, 'answer' => $a], $this->authHeaders())->assertCreated();
        }

        return $id;
    }

    private function system(): string
    {
        return collect(self::$sent)->last(fn ($s) => $s[0] === 'claude.complete')[1];
    }

    private function upload(string $kb, string $name, string $content): array
    {
        return $this->post("/api/v1/knowledge-bases/{$kb}/sources", ['type' => 'file', 'file' => UploadedFile::fake()->createWithContent($name, $content)], $this->authHeaders())
            ->assertCreated()->json('data');
    }

    public function test_each_agent_answers_from_its_own_knowledge_and_role(): void
    {
        $sales = $this->base('Sales', ['Price?' => 'The plan costs 499 rupees.']);
        $hr = $this->base('Staff only', ['Salary?' => 'Salaries are paid on the 1st.']);
        $bot = $this->bot(['knowledge_base_id' => $sales, 'instructions' => 'You are Maya. Ask for the company size.', 'temperature' => 0.7]);
        $this->postJson('/api/v1/ai/chatbots', ['name' => 'Sales'], $this->authHeaders())->assertUnprocessable();
        $this->postJson('/api/v1/ai/chatbots', ['name' => 'B', 'temperature' => 3], $this->authHeaders())->assertUnprocessable();

        self::$claudeReply = 'It costs 499 rupees.';
        $this->postJson('/api/v1/ai/agent/ask', ['question' => 'What is the price?', 'ai_chatbot_id' => $bot['id']], $this->authHeaders())
            ->assertOk()->assertJsonPath('data.answer', 'It costs 499 rupees.')->assertJsonPath('data.sources', ['Price?']);
        $this->assertStringContainsString('You are Maya', $this->system());
        $this->assertStringContainsString('499 rupees', $this->system());
        $this->assertStringNotContainsString('Salaries', $this->system());

        // A rule hands the chat over; the answer and the next ones come from the same agent and are in its history.
        $message = $this->makeInbound($this->makeContact(), 'what is the price');
        $conversation = $message->conversation;
        $this->assertTrue($this->inTenant(fn () => app(AiAgentService::class)->activateAndReply($conversation, $bot['id'])));
        $this->assertSame($bot['id'], $this->inTenant(fn () => $conversation->fresh()->ai_chatbot_id));
        $this->makeInbound($conversation->contact, 'can I talk to a human');
        $this->assertTrue(app(AiAgentService::class)->handleInbound($this->inTenant(fn () => $conversation->messages()->latest('created_at')->orderByDesc('id')->where('text', 'can I talk to a human')->first())));
        $this->assertFalse($this->inTenant(fn () => $conversation->fresh()->ai_agent_active));
        $logs = $this->getJson("/api/v1/ai/chatbots/{$bot['id']}/logs", $this->authHeaders())->assertOk()->assertJsonPath('pagination.total', 2)->json('data');
        $this->assertEqualsCanonicalizing(['replied', 'handed_off'], array_column($logs, 'status'));
        $this->getJson("/api/v1/ai/chatbots/{$bot['id']}/logs?status=replied", $this->authHeaders())
            ->assertJsonPath('data.0.question', 'what is the price')->assertJsonPath('data.0.answer', 'It costs 499 rupees.');
        $this->getJson('/api/v1/ai/chatbots', $this->authHeaders())->assertJsonPath('data.0.replies_count', 1);

        // Switched off: it neither answers nor takes chats.
        $this->patchJson("/api/v1/ai/chatbots/{$bot['id']}", ['is_active' => false], $this->authHeaders())->assertOk();
        $this->patchJson("/api/v1/conversations/{$conversation->id}", ['ai_agent_active' => true, 'ai_chatbot_id' => $bot['id']], $this->authHeaders())->assertStatus(422);
        $this->patchJson("/api/v1/ai/chatbots/{$bot['id']}", ['is_active' => true], $this->authHeaders())->assertOk();
        $this->patchJson("/api/v1/conversations/{$conversation->id}", ['ai_agent_active' => true, 'ai_chatbot_id' => $bot['id']], $this->authHeaders())
            ->assertOk()->assertJsonPath('data.ai_chatbot_id', $bot['id'])->assertJsonPath('data.ai_agent_active', true);

        // Its knowledge base can't vanish under it, and deleting the agent frees its chats.
        $this->deleteJson("/api/v1/knowledge-bases/{$sales}", [], $this->authHeaders())->assertStatus(422);
        $this->deleteJson("/api/v1/knowledge-bases/{$hr}", [], $this->authHeaders())->assertOk();
        $this->deleteJson("/api/v1/ai/chatbots/{$bot['id']}", [], $this->authHeaders())->assertOk();
        $this->assertFalse($this->inTenant(fn () => $conversation->fresh()->ai_agent_active));
    }

    public function test_default_agent_is_used_when_none_is_chosen_and_usage_is_listed(): void
    {
        $kb = $this->base('FAQ', ['Open?' => 'Open 9 to 6.']);
        $first = $this->bot(['name' => 'One', 'is_default' => true]);
        $second = $this->bot(['name' => 'Two', 'is_default' => true, 'instructions' => 'Speak like a pirate.', 'knowledge_base_id' => $kb]);
        $this->getJson("/api/v1/ai/chatbots/{$first['id']}", $this->authHeaders())->assertJsonPath('data.is_default', false);
        self::$claudeReply = 'Arr';
        $this->postJson('/api/v1/ai/agent/ask', ['question' => 'open?'], $this->authHeaders())->assertOk();
        $this->assertStringContainsString('pirate', $this->system());

        $this->postJson('/api/v1/rules', ['name' => 'To One', 'trigger_type' => 'new-message', 'action_type' => 'start-ai-agent', 'action_config' => ['ai_chatbot_id' => $first['id']], 'is_active' => true], $this->authHeaders())->assertCreated();
        $this->getJson("/api/v1/ai/chatbots/{$first['id']}/usage", $this->authHeaders())->assertJsonPath('data.rules.0.name', 'To One');
        $this->getJson("/api/v1/ai/chatbots/{$second['id']}/usage", $this->authHeaders())->assertJsonPath('data.rules', []);

        // The rule really picks that agent.
        $message = $this->makeInbound($this->makeContact(), 'are you open');
        app(RuleEngine::class)->runRulesForInbound($message);
        $this->assertSame($first['id'], $this->inTenant(fn () => $message->conversation->fresh()->ai_chatbot_id));
        $this->assertStringNotContainsString('pirate', $this->system());
    }

    public function test_shop_data_shows_products_and_only_this_customers_orders(): void
    {
        $bot = $this->bot(['store_data_enabled' => true]);
        $asha = $this->makeContact();
        $ravi = $this->makeContact('919800000002');
        $this->inTenant(function () use ($asha, $ravi) {
            Product::create(['name' => 'Leather jacket', 'sku' => 'LJ1', 'price' => 4000, 'sale_price' => 3500, 'currency' => 'INR', 'stock' => 4]);
            Product::create(['name' => 'Canvas shoes', 'price' => 900, 'currency' => 'INR', 'stock' => 0]);
            Product::create(['name' => 'Hidden jacket', 'price' => 1, 'currency' => 'INR', 'is_active' => false]);
            foreach ([[$asha, 111], [$ravi, 222]] as [$contact, $total]) {
                Order::create(['contact_id' => $contact->id, 'total_amount' => $total, 'currency' => 'INR', 'status' => 'processing']);
            }
        });
        self::$claudeReply = 'Yes';
        $message = $this->makeInbound($asha, 'Is the leather jacket in stock?');
        $this->inTenant(fn () => app(AiAgentService::class)->activateAndReply($message->conversation, $bot['id']));
        $system = $this->system();
        $this->assertStringContainsString('Leather jacket (code LJ1): 3,500.00 INR, 4 in stock', $system);
        $this->assertStringNotContainsString('Hidden jacket', $system);
        $this->assertStringContainsString('111.00', $system);
        $this->assertStringNotContainsString('222.00', $system);
    }

    public function test_files_and_pages_become_searchable_knowledge(): void
    {
        $kb = $this->base('Docs', ['Hello?' => 'Hi.']);
        $csv = $this->upload($kb, 'prices.csv', "City;Fee\nPune;40\nDelhi;\"90, express\"");
        $this->assertSame(['indexed', 'prices.csv'], [$csv['status'], $csv['name']]);
        $this->getJson("/api/v1/knowledge-bases/sources/{$csv['id']}/chunks", $this->authHeaders())->assertJsonPath('data.0.content', "City: Pune\nFee: 40\n\nCity: Delhi\nFee: 90, express");
        $this->upload($kb, 'menu.json', json_encode([['dish' => 'Dosa', 'price' => 80, 'vegan' => true], ['dish' => 'Idli', 'price' => 50]]));
        $this->upload($kb, 'policy.txt', "\xEF\xBB\xBFRefunds are paid within 7 days.\r\n\r\nExchange is free.");

        $path = tempnam(sys_get_temp_dir(), 'docx');
        $zip = new \ZipArchive;
        $zip->open($path, \ZipArchive::OVERWRITE);
        $zip->addFromString('word/document.xml', '<w:document><w:body><w:p><w:r><w:t>Warranty is two years &amp; covers parts.</w:t></w:r></w:p><w:p><w:r><w:t>Second.</w:t></w:r></w:p></w:body></w:document>');
        $zip->close();
        $word = $this->upload($kb, 'warranty.docx', file_get_contents($path));
        $this->getJson("/api/v1/knowledge-bases/sources/{$word['id']}/chunks", $this->authHeaders())->assertJsonPath('data.0.content', "Warranty is two years & covers parts.\nSecond.");

        $found = $this->postJson("/api/v1/knowledge-bases/{$kb}/query", ['query' => 'how long is a refund?'], $this->authHeaders())->assertOk()->json('data');
        $this->assertSame('policy.txt', $found[0]['title']);
        $this->postJson("/api/v1/knowledge-bases/{$kb}/query", ['query' => 'helicopter'], $this->authHeaders())->assertJsonPath('data', []);
        $this->getJson('/api/v1/knowledge-bases', $this->authHeaders())->assertJsonPath('data.0.sources_count', 4);

        self::$claudeReply = '7 days';
        $this->postJson('/api/v1/ai/agent/ask', ['question' => 'refund time?'], $this->authHeaders())->assertJsonPath('data.sources.0', 'policy.txt');
        $this->assertStringContainsString('Refunds are paid within 7 days.', $this->system());

        // Switched off, its text is not used; deleted, the file is gone.
        $policy = $this->inTenant(fn () => KnowledgeSource::where('name', 'policy.txt')->first());
        $this->patchJson("/api/v1/knowledge-bases/sources/{$policy->id}", ['is_active' => false], $this->authHeaders())->assertOk();
        $this->postJson("/api/v1/knowledge-bases/{$kb}/query", ['query' => 'refund'], $this->authHeaders())->assertJsonPath('data', []);
        Storage::disk('local')->assertExists($policy->path);
        $this->deleteJson("/api/v1/knowledge-bases/sources/{$policy->id}", [], $this->authHeaders())->assertOk();
        Storage::disk('local')->assertMissing($policy->path);

        foreach (['virus.exe' => 'x', 'empty.txt' => " \n "] as $name => $content) {
            $r = $this->post("/api/v1/knowledge-bases/{$kb}/sources", ['type' => 'file', 'file' => UploadedFile::fake()->createWithContent($name, $content)], $this->authHeaders());
            $name === 'virus.exe' ? $r->assertUnprocessable() : $r->assertJsonPath('data.status', 'failed')->assertJsonPath('data.error', 'No text was found here.');
        }
    }

    public function test_web_page_is_read_and_private_addresses_are_refused(): void
    {
        $kb = $this->base('Site');
        $page = '<html><head><title>Delivery – Shop</title><style>.x{}</style></head><body><nav>Home Menu</nav><h1>Delivery</h1><p>We deliver in <b>3 days</b>.</p><script>alert(1)</script><table><tr><td>Pune</td><td>₹40</td></tr></table></body></html>';
        $answers = ['http://93.184.216.34/old' => Http::response('', 302, ['Location' => '/delivery']), 'http://93.184.216.34/delivery' => Http::response($page, 200, ['Content-Type' => 'text/html']),
            'http://93.184.216.34/inside' => Http::response('', 302, ['Location' => 'http://169.254.169.254/latest']), '*' => Http::response('secret')];
        Http::fake($answers);
        $source = $this->postJson("/api/v1/knowledge-bases/{$kb}/sources", ['type' => 'url', 'url' => 'http://93.184.216.34/old'], $this->authHeaders())
            ->assertCreated()->assertJsonPath('data.status', 'indexed')->assertJsonPath('data.name', 'Delivery – Shop')->json('data');
        $text = $this->getJson("/api/v1/knowledge-bases/sources/{$source['id']}/chunks", $this->authHeaders())->json('data.0.content');
        $this->assertStringContainsString('We deliver in 3 days.', $text);
        $this->assertStringContainsString('Pune ₹40', $text);
        $this->assertStringNotContainsString('alert', $text);
        $this->assertStringNotContainsString('Menu', $text);

        $this->postJson("/api/v1/knowledge-bases/{$kb}/sources", ['type' => 'url', 'url' => 'http://93.184.216.34/inside'], $this->authHeaders())
            ->assertJsonPath('data.status', 'failed')->assertJsonPath('data.error', 'This address points to a private network, which is not allowed.');
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '169.254'));
        foreach (['http://127.0.0.1', 'http://[::1]/', 'http://10.0.0.5', 'http://100.64.1.1', 'http://[::ffff:10.0.0.1]/', 'http://0.0.0.0', 'http://localhost', 'file:///etc/passwd', 'ftp://example.com', 'http://user:pass@93.184.216.34', 'nonsense'] as $url) {
            $this->postJson("/api/v1/knowledge-bases/{$kb}/sources", ['type' => 'url', 'url' => $url], $this->authHeaders())->assertUnprocessable();
        }
        // A name that points inside is refused too, and a good one is pinned to the checked address.
        $fetcher = fn (array $ips) => new class($ips) extends SafeUrlFetcher
        {
            public function __construct(private array $ips) {}

            protected function resolve(string $host): array
            {
                return $this->ips;
            }
        };
        $this->assertSame('shop.test:443:93.184.216.34', $fetcher(['93.184.216.34'])->check('https://shop.test/a'));
        $this->expectException(\InvalidArgumentException::class);
        $fetcher(['93.184.216.34', '192.168.1.4'])->check('https://shop.test');
    }

    public function test_long_text_is_split_without_losing_words(): void
    {
        $text = implode(' ', array_map(fn ($i) => "word{$i}", range(1, 2000)))."\n\n".str_repeat('x', 3000);
        $chunks = KnowledgeIndexer::split($text);
        foreach ($chunks as $chunk) {
            $this->assertLessThanOrEqual(KnowledgeIndexer::CHUNK_CHARS, mb_strlen($chunk));
        }
        $this->assertSame(preg_replace('/\s+/', '', $text), preg_replace('/\s+/', '', implode('', $chunks)));
    }

    public function test_roles_tenants_and_pruning(): void
    {
        $kb = $this->base('Mine', ['a question' => 'b']);
        $bot = $this->bot([]);
        $source = $this->upload($kb, 'a.txt', 'private words');
        $this->inTenant(function () use ($bot) {
            foreach ([100, 10] as $days) {
                $l = AiChatbotLog::create(['ai_chatbot_id' => $bot['id'], 'status' => 'replied']);
                AiChatbotLog::whereKey($l->id)->update(['created_at' => now()->subDays($days)]);
            }
        });
        $this->artisan('ai:prune-logs')->assertSuccessful();
        $this->assertSame(1, $this->inTenant(fn () => AiChatbotLog::count()));

        $this->app['auth']->forgetGuards();
        $this->createTenant();
        $this->getJson("/api/v1/ai/chatbots/{$bot['id']}", $this->authHeaders())->assertNotFound();
        $this->getJson("/api/v1/ai/chatbots/{$bot['id']}/logs", $this->authHeaders())->assertNotFound();
        $this->getJson("/api/v1/knowledge-bases/sources/{$source['id']}/chunks", $this->authHeaders())->assertNotFound();
        $this->postJson("/api/v1/knowledge-bases/{$kb}/query", ['query' => 'private'], $this->authHeaders())->assertNotFound();
        $this->postJson('/api/v1/ai/chatbots', ['name' => 'X', 'knowledge_base_id' => $kb], $this->authHeaders())->assertUnprocessable();
        $this->postJson('/api/v1/ai/agent/ask', ['question' => 'private', 'ai_chatbot_id' => $bot['id']], $this->authHeaders())->assertNotFound();

        $this->app['auth']->forgetGuards();
        $this->createTenant(['contact_manager']);
        $this->getJson('/api/v1/ai/chatbots', $this->authHeaders())->assertForbidden();
    }

    public function test_pdf_files_are_read(): void
    {
        $this->createTenant();
        $kb = $this->postJson('/api/v1/knowledge-bases', ['name' => 'Shop'], $this->authHeaders())->assertCreated()->json('data.id');
        $pdf = file_get_contents(base_path('tests/Fixtures/price-list.pdf'));

        $id = $this->upload($kb, 'Price list.PDF', $pdf)['id'];
        $text = $this->getJson("/api/v1/knowledge-bases/sources/{$id}/chunks", $this->authHeaders())->json('data.0.content');
        $this->assertStringContainsString('Standard delivery costs €5 and takes 3 days.', $text);
        $this->assertStringContainsString('डिलीवरी में 3 दिन लगते हैं।', $text);

        $scan = "%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n2 0 obj<</Type/Pages/Kids[3 0 R]/Count 1>>endobj\n3 0 obj<</Type/Page/Parent 2 0 R/MediaBox[0 0 9 9]>>endobj\n";
        $at = strlen($scan);
        $scan .= "xref\n0 4\n0000000000 65535 f \n0000000009 00000 n \n0000000052 00000 n \n0000000101 00000 n \ntrailer<</Size 4/Root 1 0 R>>\nstartxref\n{$at}\n%%EOF";
        foreach (['broken.pdf' => ['not a pdf', 'could not be read'], 'cut.pdf' => [substr($pdf, 0, 9000), 'could not be read'], 'scan.pdf' => [$scan, 'has no text']] as $name => [$bytes, $error]) {
            $source = $this->post("/api/v1/knowledge-bases/{$kb}/sources", ['type' => 'file', 'file' => UploadedFile::fake()->createWithContent($name, $bytes)], $this->authHeaders())
                ->assertCreated()->assertJsonPath('data.status', 'failed')->json('data');
            $this->assertStringContainsString($error, $source['error'], $name);
        }
    }
}
