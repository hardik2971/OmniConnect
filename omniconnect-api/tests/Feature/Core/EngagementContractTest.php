<?php

namespace Tests\Feature\Core;

use App\Events\Domain\ContactCreated;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\MessageTemplate;
use App\Services\Contacts\ContactService;
use App\Support\Tenant;
use Illuminate\Support\Facades\Event;

/**
 * Contacts, segments, import, blocked numbers, templates, inbox "New chat", reactions, groups and calls,
 * driven with the exact bodies omniconnect-front sends.
 */
class EngagementContractTest extends CoreTestCase
{
    public function test_contact_form_create_and_edit(): void
    {
        $this->createTenant();
        Event::fake([ContactCreated::class]);
        $this->api()->postJson('/api/v1/contact-sources', ['name' => 'Website'])->assertCreated();

        // contact-form.tsx: cleared email/source are null, tags are names.
        $id = $this->api()->postJson('/api/v1/contacts', [
            'name' => 'Asha', 'country_code' => '91', 'contact_no' => '9876543210', 'email' => null, 'source' => 'Website',
            'tags' => ['vip'], 'allow_campaign' => true,
        ])->assertCreated()->assertJsonPath('data.wa_id', '919876543210')->assertJsonPath('data.source', 'Website')->json('data.id');

        // The tag picker reads /tags/names: [{id, name}] objects (the front maps them to names).
        $this->api()->getJson('/api/v1/tags/names')->assertOk()->assertJsonPath('data.0.name', 'vip')->assertJsonStructure(['data' => [['id', 'name']]]);

        // Editing without touching the number omits country_code/contact_no; clearing email/source sends null.
        $this->api()->patchJson("/api/v1/contacts/{$id}", [
            'name' => 'Asha P', 'email' => null, 'source' => null, 'tags' => ['vip', 'lead'], 'allow_campaign' => false,
        ])->assertOk()->assertJsonPath('data.name', 'Asha P')->assertJsonPath('data.wa_id', '919876543210')
            ->assertJsonPath('data.allow_campaign', false);
        $this->api()->patchJson("/api/v1/contacts/{$id}", ['name' => 'Asha', 'email' => 'asha@example.com', 'source' => 'Website', 'tags' => [], 'allow_campaign' => true])
            ->assertOk()->assertJsonPath('data.email', 'asha@example.com')->assertJsonPath('data.tags', []);
    }

    public function test_attribute_keys_keep_options_only_for_dropdowns(): void
    {
        $this->createTenant();
        // attributes-view.tsx toBody: options only when type is dropdown.
        $this->api()->postJson('/api/v1/attribute-keys', ['name' => 'plan', 'type' => 'dropdown', 'options' => ['Free', 'Pro']])
            ->assertCreated()->assertJsonPath('data.options', ['Free', 'Pro']);
        $this->api()->postJson('/api/v1/attribute-keys', ['name' => 'city', 'type' => 'text', 'options' => []])->assertCreated();
    }

    public function test_segment_builder_operators_preview_and_save(): void
    {
        $this->createTenant();
        $this->api()->postJson('/api/v1/contacts', ['name' => 'Pune VIP', 'country_code' => '91', 'contact_no' => '9000000001', 'tags' => ['vip'], 'attributes' => [['key' => 'city', 'value' => 'Pune']]])->assertCreated();
        $this->api()->postJson('/api/v1/contacts', ['name' => 'Delhi', 'country_code' => '91', 'contact_no' => '9000000002', 'tags' => ['lead'], 'attributes' => [['key' => 'city', 'value' => 'Delhi']]])->assertCreated();
        $this->api()->postJson('/api/v1/contacts', ['name' => 'Nowhere', 'country_code' => '91', 'contact_no' => '9000000003', 'tags' => []])->assertCreated();

        $preview = fn (array $conditions, string $match = 'all') => $this->api()->postJson('/api/v1/segments/preview', ['rules' => ['match' => $match, 'conditions' => $conditions]]);

        // segments-view.tsx: {match, conditions:[{field, operator, value}]} with has/not_has, is_set/is_not_set and attribute:<key>.
        $preview([['field' => 'tag', 'operator' => 'has', 'value' => 'vip']])->assertOk()->assertJsonPath('data.count', 1)->assertJsonPath('data.sample.0.name', 'Pune VIP');
        $preview([['field' => 'tag', 'operator' => 'not_has', 'value' => 'vip']])->assertOk()->assertJsonPath('data.count', 2);
        $preview([['field' => 'attribute:city', 'operator' => 'is_set', 'value' => '']])->assertOk()->assertJsonPath('data.count', 2);
        $preview([['field' => 'attribute:city', 'operator' => 'is_not_set', 'value' => '']])->assertOk()->assertJsonPath('data.count', 1);
        $preview([['field' => 'attribute:city', 'operator' => 'equals', 'value' => 'Delhi']])->assertOk()->assertJsonPath('data.sample.0.name', 'Delhi');
        $preview([['field' => 'allow_campaign', 'operator' => 'equals', 'value' => 'true'], ['field' => 'tag', 'operator' => 'has', 'value' => 'lead']], 'any')
            ->assertOk()->assertJsonPath('data.count', 3);

        $rules = ['match' => 'all', 'conditions' => [['field' => 'tag', 'operator' => 'has', 'value' => 'vip'], ['field' => 'attribute:city', 'operator' => 'contains', 'value' => 'Pu']]];
        $seg = $this->api()->postJson('/api/v1/segments', ['name' => 'Pune VIPs', 'description' => '', 'rules' => $rules])->assertCreated()->assertJsonPath('data.contacts_count', 1);
        $id = $seg->json('data.id');
        $this->api()->getJson("/api/v1/segments/{$id}/contacts")->assertOk()->assertJsonPath('pagination.total', 1);
        $this->api()->patchJson("/api/v1/segments/{$id}", ['name' => 'VIPs', 'description' => '', 'rules' => ['match' => 'all', 'conditions' => [['field' => 'tag', 'operator' => 'has', 'value' => 'vip']]]])->assertOk();

        $this->api()->postJson('/api/v1/segments/preview', ['rules' => ['match' => 'all', 'conditions' => [['field' => 'tag', 'operator' => 'bogus', 'value' => 'x']]]])->assertStatus(422);
    }

    public function test_csv_import_check_import_and_row_cap(): void
    {
        $this->createTenant();
        $this->api()->postJson('/api/v1/contacts', ['name' => 'Existing', 'country_code' => '91', 'contact_no' => '9876500001'])->assertCreated();

        // import-view.tsx: rows become ContactBody objects; international numbers go raw without a country code.
        $row = fn (string $name, string $no, ?string $cc = '91', array $attrs = []) => array_filter([
            'name' => $name, 'contact_no' => $no, 'country_code' => $cc, 'tags' => ['csv'], 'attributes' => $attrs, 'allow_campaign' => true,
        ], fn ($v) => $v !== null);
        $contacts = [
            $row('Existing again', '9876500001'),
            $row('New one', '9876500002', '91', [['key' => 'city', 'value' => 'Pune']]),
            $row('Repeat', '9876500002'),
            $row('London', '+44 7700 900123', null),
            $row('Broken', '123'),
        ];

        $this->api()->postJson('/api/v1/contacts/import/validate', ['contacts' => $contacts])->assertOk()
            ->assertJsonPath('data.valid', 3)->assertJsonPath('data.new', 2)->assertJsonPath('data.existing', 1)
            ->assertJsonPath('data.duplicates', 1)->assertJsonPath('data.invalid', 1);

        $this->api()->postJson('/api/v1/contacts/import', ['contacts' => $contacts, 'tags' => ['csv'], 'update_existing' => false])->assertOk()
            ->assertJsonPath('data.created', 2)->assertJsonPath('data.updated', 0);
        // Existing contacts are not overwritten but do get the import tags.
        $this->api()->getJson('/api/v1/contacts?tag=csv')->assertOk()->assertJsonPath('pagination.total', 3);
        $this->api()->getJson('/api/v1/contacts?search=447700900123')->assertOk()->assertJsonPath('data.0.name', 'London');

        // The front and the API share the same 10,000-row cap.
        $this->assertSame(10000, ContactService::IMPORT_MAX_ROWS);
        $tooMany = array_fill(0, ContactService::IMPORT_MAX_ROWS + 1, ['contact_no' => '1']);
        $this->api()->postJson('/api/v1/contacts/import/validate', ['contacts' => $tooMany])->assertStatus(422)->assertJsonValidationErrors('contacts');
    }

    public function test_block_and_unblock_a_number(): void
    {
        $this->createTenant();
        Event::fake([ContactCreated::class]);

        // blocked-view.tsx BlockNumberDialog: {country_code, contact_no, name}.
        $id = $this->api()->postJson('/api/v1/blocked-contacts', ['country_code' => '91', 'contact_no' => '98765 43210', 'name' => 'Spammer'])
            ->assertCreated()->assertJsonPath('data.wa_id', '919876543210')->assertJsonPath('data.name', 'Spammer')->json('data.id');
        Event::assertNotDispatched(ContactCreated::class);
        $this->assertTrue(collect($this->graphCalls)->contains(fn ($c) => str_ends_with($c['url'], '/111222333/block_users') && $c['method'] === 'POST'));

        $this->api()->getJson('/api/v1/blocked-contacts')->assertOk()->assertJsonPath('pagination.total', 1)->assertJsonPath('data.0.id', $id);
        // Blocking again is a no-op; a bad number is refused.
        $this->api()->postJson('/api/v1/blocked-contacts', ['phone' => '+919876543210'])->assertOk();
        $this->api()->postJson('/api/v1/blocked-contacts', ['country_code' => '91', 'contact_no' => '12'])->assertStatus(422)->assertJsonValidationErrors('contact_no');

        // Unblock goes by id (works with masked numbers).
        $this->api()->deleteJson("/api/v1/blocked-contacts/{$id}")->assertOk();
        $this->api()->getJson('/api/v1/blocked-contacts')->assertOk()->assertJsonPath('pagination.total', 0);
        $this->assertFalse((bool) Tenant::run($this->business->id, fn () => Contact::findOrFail($id)->is_blocked));
    }

    public function test_template_draft_without_meta_then_submit_later(): void
    {
        $this->createTenant(['owner'], false);
        $components = [['type' => 'BODY', 'text' => 'Hello {{1}}', 'example' => ['body_text' => [['Asha']]]]];

        // template-editor.tsx "Save draft": submit false. Works without a WhatsApp connection and calls nobody.
        $id = $this->api()->postJson('/api/v1/message-templates', ['name' => 'welcome_note', 'category' => 'UTILITY', 'language' => 'en', 'components' => $components, 'allow_category_change' => true, 'submit' => false])
            ->assertCreated()->assertJsonPath('data.status', 'DRAFT')->json('data.id');
        $this->assertSame([], $this->graphCalls);
        $this->api()->getJson('/api/v1/message-templates?status=DRAFT')->assertOk()->assertJsonPath('pagination.total', 1);

        // Submitting while disconnected explains what to do.
        $this->api()->patchJson("/api/v1/message-templates/{$id}", ['category' => 'UTILITY', 'components' => $components, 'allow_category_change' => true, 'submit' => true])
            ->assertStatus(422)->assertJsonValidationErrors('submit');

        // Once connected, "Submit for review" on the draft sends it to Meta.
        $this->business->update(['channel_status' => 'connected', 'phone_number_id' => '111222333', 'waba_id' => '444555666', 'access_token' => 'test-token']);
        $this->api()->patchJson("/api/v1/message-templates/{$id}", ['submit' => true])->assertOk()->assertJsonPath('data.status', 'PENDING');
        $call = collect($this->graphCalls)->first(fn ($c) => str_ends_with($c['url'], '/444555666/message_templates'));
        $this->assertNotNull($call);
        $this->assertSame('welcome_note', $call['body']['name']);
        $this->assertSame('UTILITY', $call['body']['category']);
    }

    public function test_new_chat_with_a_template_and_reactions(): void
    {
        $this->createTenant();
        Tenant::run($this->business->id, fn () => MessageTemplate::create([
            'name' => 'hello_again', 'language' => 'en', 'category' => 'UTILITY', 'status' => 'APPROVED',
            'components' => [['type' => 'BODY', 'text' => 'Hi {{1}}, we are here.']],
        ]));

        // new-chat-dialog.tsx: a new number plus the template picker's {"1": "..."} variables.
        $res = $this->api()->postJson('/api/v1/conversations', [
            'contact_no' => '9876543210', 'country_code' => '91', 'name' => 'Asha',
            'template' => ['name' => 'hello_again', 'language' => 'en', 'variables' => ['1' => 'Asha']],
        ])->assertCreated();
        $conversationId = $res->json('data.id');
        $this->assertNotNull($res->json('data.message.id'));
        $sent = collect($this->graphCalls)->first(fn ($c) => ($c['body']['type'] ?? null) === 'template');
        $this->assertSame('919876543210', $sent['body']['to']);
        $this->assertSame('Asha', $sent['body']['template']['components'][0]['parameters'][0]['text']);

        // An existing contact without a template just opens the chat (same conversation).
        $contactId = Tenant::run($this->business->id, fn () => Conversation::findOrFail($conversationId)->contact_id);
        $this->api()->postJson('/api/v1/conversations', ['contact_id' => $contactId])->assertCreated()->assertJsonPath('data.id', $conversationId);

        // message-bubble.tsx reaction picker: POST react {emoji}; "" removes it.
        $this->webhook($this->inboundPayload('919876543210', 'wamid.IN1', ['type' => 'text', 'text' => ['body' => 'Thanks!']]))->assertOk();
        $inbound = collect($this->api()->getJson("/api/v1/conversations/{$conversationId}/messages")->json('data'))->firstWhere('direction', 'in');
        $this->api()->postJson("/api/v1/conversations/{$conversationId}/messages/{$inbound['id']}/react", ['emoji' => '👍'])->assertOk()
            ->assertJsonPath('data.id', $inbound['id']);
        $reaction = collect($this->graphCalls)->last(fn ($c) => ($c['body']['type'] ?? null) === 'reaction');
        $this->assertSame('👍', $reaction['body']['reaction']['emoji']);
        $this->assertSame('wamid.IN1', $reaction['body']['reaction']['message_id']);
        $this->api()->postJson("/api/v1/conversations/{$conversationId}/messages/{$inbound['id']}/react", ['emoji' => ''])->assertOk();

        // Typing indicator ping from the composer.
        $this->api()->postJson("/api/v1/conversations/{$conversationId}/typing")->assertOk();
    }

    public function test_group_participants_must_be_valid_numbers(): void
    {
        $this->createTenant();
        // A bare national number uses the default region (like contacts); a number that cannot be resolved is refused before calling Meta.
        $this->api()->postJson('/api/v1/groups', ['name' => 'Club', 'description' => '', 'participants' => ['+919876543210', '12345']])
            ->assertStatus(422)->assertJsonValidationErrors('participants');
    }

    public function test_calls_list_search(): void
    {
        $this->createTenant();
        $ids = Tenant::run($this->business->id, function () {
            $a = Contact::create(['name' => 'Asha', 'country_code' => '91', 'phone' => '9876543210', 'wa_id' => '919876543210']);
            $b = Contact::create(['name' => 'Bala', 'country_code' => '91', 'phone' => '9876543211', 'wa_id' => '919876543211']);
            foreach ([$a, $b] as $c) {
                $conversation = Conversation::create(['contact_id' => $c->id, 'status' => 'open']);
                \App\Models\Call::create(['conversation_id' => $conversation->id, 'contact_id' => $c->id, 'direction' => 'incoming', 'status' => 'completed', 'meta_call_id' => 'wacid.'.$c->wa_id, 'duration_seconds' => 42]);
            }

            return [$a->id, $b->id];
        });

        $this->api()->getJson('/api/v1/calling/calls?page=1&per_page=20&search=bala')->assertOk()
            ->assertJsonPath('pagination.total', 1)->assertJsonPath('data.0.contact.id', $ids[1])
            ->assertJsonPath('data.0.direction', 'inbound')->assertJsonPath('data.0.contact.phone', '+919876543211');
        $this->api()->getJson('/api/v1/calling/calls?search=3210')->assertOk()->assertJsonPath('pagination.total', 1)->assertJsonPath('data.0.contact.name', 'Asha');
        $this->api()->getJson('/api/v1/calling/calls')->assertOk()->assertJsonPath('pagination.total', 2);
    }
}
