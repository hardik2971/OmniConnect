<?php

namespace Database\Seeders\Growth;

use App\Models\ChatbotTemplate;
use Illuminate\Database\Seeder;

/**
 * Global chatbot starter templates (ported from the reference seed data). Idempotent upsert
 * keyed by `slug`; sort_order follows the data file order. Every template is English.
 */
class ChatbotTemplateSeeder extends Seeder
{
    public function run(): void
    {
        $items = json_decode(file_get_contents(__DIR__.'/data/chatbot_templates.json'), true, 512, JSON_THROW_ON_ERROR);

        foreach ($items as $index => $item) {
            ChatbotTemplate::updateOrCreate(['slug' => $item['id']], [
                'name' => $item['name'],
                'description' => $item['description'] ?? '',
                'industry' => $item['industry'] ?? [],
                'metrics' => $item['metrics'] ?? '',
                'category' => $item['category'],
                'language' => 'english',
                'flow' => $item['flow'],
                'sort_order' => $index,
            ]);
        }
    }
}
