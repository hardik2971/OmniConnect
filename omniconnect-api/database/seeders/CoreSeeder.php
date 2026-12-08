<?php

namespace Database\Seeders;

use App\Models\TemplateCatalog;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/** Core reference data: the WhatsApp template catalog (upsert by slug; entries removed from the file are deleted). */
class CoreSeeder extends Seeder
{
    public function run(): void
    {
        $file = database_path('seeders/data/template_catalog.json');
        $entries = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);

        DB::transaction(function () use ($entries) {
            $slugs = [];
            foreach ($entries as $i => $e) {
                $slugs[] = $e['slug'];
                $row = TemplateCatalog::firstOrNew(['slug' => $e['slug']]);
                $row->fill([
                    'name' => $e['name'],
                    'category' => strtoupper($e['category']),
                    'industry' => $e['industry'],
                    'language' => strtoupper($e['language'] ?? 'EN'),
                    'header' => $e['header'] ?? null,
                    'body' => $e['body'],
                    'footer' => $e['footer'] ?? null,
                    'buttons' => $e['buttons'] ?? [],
                    'samples' => $e['samples'] ?? [],
                    'is_top' => (bool) ($e['is_top'] ?? false),
                    'is_new' => (bool) ($e['is_new'] ?? false),
                    'sort_order' => (int) ($e['sort_order'] ?? $i),
                ])->save();
            }
            TemplateCatalog::whereNotIn('slug', $slugs)->delete();
        });

        $this->command?->info('Template catalog: '.count($entries).' entries.');
    }
}
