<?php

namespace Tests\Feature\Core;

use App\Events\Domain\ContactCreated;
use Illuminate\Support\Facades\Event;

class ContactsTest extends CoreTestCase
{
    public function test_contact_crud_with_tags_and_attributes(): void
    {
        $this->createTenant();
        Event::fake([ContactCreated::class]);

        $res = $this->api()->postJson('/api/v1/contacts', [
            'name' => 'Asha', 'country_code' => '91', 'contact_no' => '98765 43210', 'email' => 'asha@example.com',
            'tags' => ['vip'], 'attributes' => [['key' => 'city', 'value' => 'Pune']],
        ]);
        $res->assertCreated()
            ->assertJsonPath('data.wa_id', '919876543210')
            ->assertJsonPath('data.tags', ['vip'])
            ->assertJsonPath('data.attributes.0.key', 'city')
            ->assertJsonPath('data.source', 'App');
        Event::assertDispatched(ContactCreated::class);
        $id = $res->json('data.id');

        $this->api()->postJson('/api/v1/contacts', ['country_code' => '91', 'contact_no' => '9876543210'])->assertStatus(422); // duplicate
        $this->api()->postJson('/api/v1/contacts', ['contact_no' => '12'])->assertStatus(422); // invalid

        $this->api()->patchJson("/api/v1/contacts/{$id}", ['name' => 'Asha P', 'tags' => ['vip', 'lead']])
            ->assertOk()->assertJsonPath('data.name', 'Asha P')->assertJsonPath('data.tags', fn ($t) => collect($t)->sort()->values()->all() === ['lead', 'vip']);

        $this->api()->getJson('/api/v1/contacts?tag=lead')->assertOk()->assertJsonPath('pagination.total', 1);
        $this->api()->getJson('/api/v1/contacts?search=98765')->assertOk()->assertJsonPath('data.0.id', $id);
        $this->api()->getJson('/api/v1/attribute-keys/names')->assertOk()->assertJsonPath('data', ['city']);

        $this->api()->deleteJson("/api/v1/contacts/{$id}")->assertOk();
        $this->api()->getJson("/api/v1/contacts/{$id}")->assertNotFound();
    }

    public function test_import_validate_import_and_export(): void
    {
        $this->createTenant();
        $rows = [
            ['name' => 'One', 'contact_no' => '+44 7700 900123', 'city' => 'London'],
            ['name' => 'Two', 'contact_no' => '9876500001'],
            ['name' => 'Dup', 'contact_no' => '09876500001'],
            ['name' => 'Bad', 'contact_no' => '123'],
        ];
        $this->api()->postJson('/api/v1/contacts/import/validate', ['contacts' => $rows, 'default_region' => 'IN'])
            ->assertOk()->assertJsonPath('data.valid', 2)->assertJsonPath('data.duplicates', 1)->assertJsonPath('data.invalid', 1);

        $this->api()->postJson('/api/v1/contacts/import', ['contacts' => $rows, 'tags' => ['imported'], 'default_region' => 'IN'])
            ->assertOk()->assertJsonPath('data.created', 2)->assertJsonPath('data.skipped', 2);

        $this->api()->getJson('/api/v1/contacts?tag=imported')->assertJsonPath('pagination.total', 2);
        $this->api()->getJson('/api/v1/contacts?search=447700900123')->assertJsonPath('data.0.attributes.0.value', 'London');

        // Re-import with update_existing updates instead of skipping.
        $this->api()->postJson('/api/v1/contacts/import', ['rows' => [['name' => 'Two Updated', 'contact_no' => '9876500001']], 'update_existing' => true])
            ->assertOk()->assertJsonPath('data.updated', 1);

        $csv = $this->api()->postJson('/api/v1/contacts/export', [])->assertOk();
        $this->assertStringContainsString('text/csv', $csv->headers->get('Content-Type'));
        $this->assertStringContainsString('Two Updated', $csv->getContent());
        $this->assertStringContainsString('+447700900123', $csv->getContent());
    }

    public function test_segment_preview_and_dynamic_members(): void
    {
        $this->createTenant();
        $this->api()->postJson('/api/v1/contacts', ['name' => 'Pune A', 'contact_no' => '9000000001', 'attributes' => ['city' => 'Pune']])->assertCreated();
        $this->api()->postJson('/api/v1/contacts', ['name' => 'Delhi B', 'contact_no' => '9000000002', 'attributes' => ['city' => 'Delhi']])->assertCreated();

        $rules = ['match' => 'all', 'filters' => [['field' => 'attribute', 'key' => 'city', 'operator' => 'equals', 'value' => 'Pune']]];
        $this->api()->postJson('/api/v1/segments/preview', ['rules' => $rules])->assertOk()->assertJsonPath('data.count', 1)->assertJsonPath('data.sample.0.name', 'Pune A');

        $seg = $this->api()->postJson('/api/v1/segments', ['name' => 'Pune', 'rules' => $rules])->assertCreated()->assertJsonPath('data.contacts_count', 1);
        $this->api()->getJson('/api/v1/segments/'.$seg->json('data.id').'/contacts')->assertOk()->assertJsonPath('pagination.total', 1);
    }
}
