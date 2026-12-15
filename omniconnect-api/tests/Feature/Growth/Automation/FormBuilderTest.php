<?php

namespace Tests\Feature\Growth\Automation;

use App\Models\WhatsappFlow;
use App\Services\WhatsAppFlows\FlowJsonBuilder;
use Tests\Feature\Growth\GrowthTestCase;

/** Visual form builder: the new question types, the description and subtitle, and the check before publishing. */
class FormBuilderTest extends GrowthTestCase
{
    private function screens(): array
    {
        return [
            ['title' => 'About you', 'subtitle' => 'Takes one minute', 'button_label' => 'Next', 'fields' => [
                ['type' => 'dropdown', 'label' => 'Company size', 'required' => true, 'options' => ['1 to 10', 'More than 10']],
                ['type' => 'multi-choice', 'label' => 'Topics', 'required' => false, 'options' => ['Sales', 'Support']],
                ['type' => 'opt-in', 'label' => 'Send me news', 'required' => false],
            ]],
            ['title' => 'Your visit', 'button_label' => 'Send', 'fields' => [
                ['type' => 'rating', 'label' => 'How was it?', 'required' => true, 'supporting_text' => 'Five is best'],
            ]],
        ];
    }

    private function create(array $extra = []): array
    {
        return $this->withHeaders($this->authHeaders())->postJson('/api/v1/whatsapp-flows', $extra + [
            'name' => 'Feedback', 'description' => 'After each visit', 'categories' => ['SURVEY'], 'screens' => $this->screens(),
        ])->assertCreated()->json('data');
    }

    public function test_new_question_types_are_saved_and_become_whatsapp_components(): void
    {
        $this->createTenant();
        $flow = $this->create();

        $this->assertSame('After each visit', $flow['description']);
        $this->assertFalse($flow['custom_json']);
        $this->assertSame('Takes one minute', $flow['screens'][0]['subtitle']);
        $this->assertNull($flow['screens'][1]['subtitle']);

        [$first, $second] = $flow['json']['screens'];
        $children = $first['layout']['children'][0]['children'];
        $this->assertSame(['TextSubheading', 'Dropdown', 'CheckboxGroup', 'OptIn', 'Footer'], array_column($children, 'type'));
        $rating = $second['layout']['children'][0]['children'][0];
        $this->assertSame('RadioButtonsGroup', $rating['type']);
        $this->assertSame(['5', '4', '3', '2', '1'], array_column($rating['data-source'], 'id'));
        // Answers carried to the second screen keep their type, or WhatsApp refuses the form.
        $this->assertSame('string', $second['data']['feedback_company_size']['type']);
        $this->assertSame('array', $second['data']['feedback_topics']['type']);
        $this->assertSame('boolean', $second['data']['feedback_send_me_news']['type']);
    }

    public function test_form_json_reads_back_as_the_same_screens(): void
    {
        $screens = $this->screens();
        $back = FlowJsonBuilder::parseScreens(json_decode(json_encode(FlowJsonBuilder::build('Feedback', $screens)), true));

        $this->assertSame('Takes one minute', $back[0]['subtitle']);
        $this->assertSame(['dropdown', 'multi-choice', 'opt-in'], array_column($back[0]['fields'], 'type'));
        $this->assertSame(['1 to 10', 'More than 10'], $back[0]['fields'][0]['options']);
        $this->assertSame('rating', $back[1]['fields'][0]['type']);
        $this->assertSame('Five is best', $back[1]['fields'][0]['supporting_text']);
    }

    public function test_an_unfinished_form_can_be_saved_but_not_published(): void
    {
        $this->createTenant();
        $this->business->forceFill(['trial_ends_at' => now()->addDays(7)])->save();
        $flow = $this->create(['screens' => [['title' => 'One', 'button_label' => 'Send', 'fields' => [
            ['type' => 'short-answer', 'label' => '', 'required' => false],
            ['type' => 'dropdown', 'label' => 'Size', 'required' => false, 'options' => []],
            ['type' => 'single-choice', 'label' => 'Colour', 'required' => false, 'options' => ['Red', 'red']],
            ['type' => 'single-choice', 'label' => 'Shape', 'required' => false, 'options' => ['Round', '']],
        ]]]]);

        $url = '/api/v1/whatsapp-flows/'.$flow['id'];
        $errors = $this->patchJson($url, ['status' => 'PUBLISHED'], $this->authHeaders())->assertStatus(422)->json('errors.screens');
        $this->assertSame([
            'Screen 1, item 1: write the question.',
            'Screen 1, item 2: add at least one option.',
            'Screen 1, item 3: two options are the same.',
            'Screen 1, item 4: fill in or remove the empty option.',
        ], $errors);

        $this->patchJson($url, ['status' => 'PUBLISHED', 'screens' => [['title' => 'One', 'fields' => [['type' => 'large-heading', 'label' => 'Hello']]]]], $this->authHeaders())
            ->assertStatus(422)->assertJsonPath('errors.screens.0', 'Add at least one question.');
        $this->inTenant(fn () => $this->assertSame(WhatsappFlow::DRAFT, WhatsappFlow::findOrFail($flow['id'])->status));
    }

    public function test_a_copy_keeps_the_description_subtitle_and_hand_written_json(): void
    {
        $this->createTenant();
        $flow = $this->create();
        $copy = $this->postJson("/api/v1/whatsapp-flows/{$flow['id']}/duplicate", [], $this->authHeaders())->assertCreated()->json('data');
        $this->assertSame('After each visit', $copy['description']);
        $this->assertSame('Takes one minute', $copy['screens'][0]['subtitle']);

        // Parts the builder can't show must survive a copy.
        $json = ['version' => '6.0', 'screens' => [['id' => 'HOME', 'title' => 'Home', 'terminal' => true, 'layout' => ['type' => 'SingleColumnLayout', 'children' => [
            ['type' => 'Image', 'src' => 'abc'], ['type' => 'TextInput', 'name' => 'q', 'label' => 'Name'],
        ]]]]];
        $this->patchJson("/api/v1/whatsapp-flows/{$flow['id']}", ['json' => $json], $this->authHeaders())->assertOk()->assertJsonPath('data.custom_json', true);
        $copy = $this->postJson("/api/v1/whatsapp-flows/{$flow['id']}/duplicate", [], $this->authHeaders())->assertCreated()->json('data');
        $this->assertTrue($copy['custom_json']);
        $this->assertSame('Image', $copy['json']['screens'][0]['layout']['children'][0]['type']);

        // Saving questions from the builder replaces the document.
        $this->patchJson("/api/v1/whatsapp-flows/{$copy['id']}", ['screens' => $this->screens()], $this->authHeaders())->assertOk()
            ->assertJsonPath('data.custom_json', false)->assertJsonPath('data.json.screens.0.id', 'SCREEN_A');
    }
}
