<?php

namespace App\Services\Bot;

use App\Models\BotNode;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\MessageTemplate;
use App\Services\Commerce\ProductSearch;
use App\Services\Inbox\BusinessHoursService;
use App\Services\Phone\VoiceFlow;
use App\Support\Tenant;
use Illuminate\Support\Collection;

/**
 * Dry run of a chatbot graph, saved or not. It sends nothing and changes nothing: steps that would act are only
 * described, and where the outcome depends on the outside world (a payment, a web service, a form, time passing)
 * it stops and asks which way to go. The caller passes `state` back to continue.
 */
class BotFlowSimulator
{
    private array $steps = [];

    /** @var Collection<string, BotNode> */
    private Collection $nodes;

    private Collection $edges;

    private array $variables = [];

    private array $attrs = [];

    private array $tags = [];

    private string $message = '';

    public function __construct(private BotEngine $engine) {}

    /**
     * @param  array{node_id: string, variables?: array, attributes?: array, tags?: array, last_message?: string}|null  $state
     * @return array{steps: array, status: string, waiting: ?array, state: ?array}
     */
    public function run(array $nodes, array $edges, ?Contact $contact, ?string $message, ?string $outcome, ?array $state): array
    {
        $this->steps = [];
        $this->nodes = BotService::unsavedNodes($nodes)->keyBy('id');
        $this->edges = collect($edges)->sortBy(fn ($e) => $e['sort_order'] ?? 0)->values();
        $this->variables = $this->strings($state['variables'] ?? []);
        $this->attrs = array_merge(BotText::contactAttributes($contact), $this->strings($state['attributes'] ?? []));
        $this->tags = $state ? array_values($this->strings($state['tags'] ?? [])) : $this->tagsOf($contact);
        $this->message = (string) ($message ?? $state['last_message'] ?? '');

        if ($state === null) {
            $start = $this->nodes->first(fn ($n) => $n->is_start_node) ?? $this->nodes->first();

            return $start ? $this->walk($start->id) : $this->finish('error', 'Add at least one step first.');
        }
        $node = $this->nodes->get((string) $state['node_id']);
        if (! $node) {
            return $this->finish('error', 'That step is no longer in the chatbot. Start again.');
        }

        return $this->resume($node, $message, $outcome);
    }

    private function resume($node, ?string $message, ?string $outcome): array
    {
        if (VoiceFlow::isVoiceStep((string) $node->node_type)) {
            return $this->resumeVoice($node, $message, $outcome);
        }
        if ($outcome !== null) {
            return $this->follow($node, $outcome === 'next' ? null : $outcome);
        }
        $answer = trim((string) $message);
        $save = trim((string) $node->save_variable);

        if ($node->node_type === 'wait_reply') {
            $this->remember($save, $answer);

            return $this->follow($node, 'replied');
        }

        $options = $this->optionsOf($node);
        $inputType = strtolower((string) ($node->input_type ?: 'text'));
        if ($node->node_type === 'question' && $node->choice_source === 'date' && mb_strtolower($answer) === mb_strtolower(BotEngine::VIEW_MORE_DATES)) {
            $this->variables['__date_page'] = (string) (((int) ($this->variables['__date_page'] ?? 0)) + 1);

            return $this->walk($node->id);
        }
        if ($options) {
            $index = collect($options)->search(fn ($o) => mb_strtolower(trim($o)) === mb_strtolower($answer));
            if ($index === false && ! $this->elseBranchFollows($node->id)) {
                $this->step($node, 'note', 'Not one of the options, so the chatbot asks again.');

                return $this->wait($node, $options);
            }
            $this->remember($save, $index === false ? $answer : $options[$index]);

            return $this->follow($node, $index === false || $node->choice_source === 'date' ? null : 'opt_'.($index + 1), optional: true);
        }
        if ($problem = BotRules::answerProblem($inputType, $answer)) {
            $this->step($node, 'message', $problem."\n\n".$this->text($node->content_text));

            return $this->wait($node, []);
        }
        $this->remember($save, $inputType === 'phone' ? BotRules::phoneDigits($answer) : $answer);

        return $this->follow($node, null);
    }

    private function walk(string $nodeId): array
    {
        for ($hops = 0; $hops < BotEngine::MAX_HOPS; $hops++) {
            $node = $this->nodes->get($nodeId);
            if (! $node) {
                return $this->finish('completed');
            }
            $result = $this->visit($node);
            if (is_array($result)) {
                return $result;
            }
            $next = $this->target($nodeId, $result === '' ? null : $result);
            if ($next === null) {
                return $this->finish('completed');
            }
            $nodeId = $next;
        }

        return $this->finish('error', 'The chatbot goes round in circles without waiting for the customer.');
    }

    /** One step: a string is the branch to follow ('' = the plain output), an array ends or pauses the run. */
    private function visit($node): string|array
    {
        $note = function (string $text, string $branch = '') use ($node): string {
            $this->step($node, 'action', $text);

            return $branch;
        };
        $outcome = function (string $text, array $options) use ($node): array {
            $this->step($node, 'action', $text);

            return $this->finish('waiting', null, [
                'kind' => 'outcome', 'options' => array_map(fn ($id, $label) => ['id' => (string) $id, 'label' => $label], array_keys($options), $options),
            ], $node->id);
        };

        switch ($node->node_type) {
            case 'message':
                $options = $this->optionsOf($node);
                $files = count($node->media_items ?? []) ?: ($node->bot_media_id ? 1 : 0);
                $this->step($node, 'message', trim($this->text($node->content_text).($files ? "\n[".($files === 1 ? '1 file' : "{$files} files").']' : '')), $options);

                return $options ? $this->wait($node, $options) : '';

            case 'question':
                $options = $this->optionsOf($node);
                $this->step($node, 'message', $this->text($node->content_text), $options);

                return $this->wait($node, $options);

            case 'template':
                $template = $node->template_id ? MessageTemplate::find($node->template_id) : null;
                $body = collect($template?->components ?? [])->first(fn ($c) => strtoupper((string) ($c['type'] ?? '')) === 'BODY')['text'] ?? '';
                foreach ($node->notify_template_variables ?? [] as $key => $value) {
                    $body = str_replace('{{'.$key.'}}', $this->text((string) $value), $body);
                }
                $this->step($node, 'message', $template ? "[Template {$template->name}]\n{$body}" : '[No template chosen]');

                return '';

            case 'catalog':
            case 'product':
                return $note($node->node_type === 'catalog' ? 'Would send the product set' : 'Would send '.count($node->product_ids ?? []).' catalog products');

            case 'condition':
                $index = BotRules::match($node->conditions ?? [], $this->variables, $this->attrs, $this->tags);
                $this->step($node, 'branch', $index < 0 ? 'No rule matched, so it follows Else' : 'Rule '.($index + 1).' matched');

                return $index < 0 ? 'default' : (string) $index;

            case 'whatsapp_flow':
                return $outcome('Would open the form: '.($this->text($node->content_text) ?: 'no text'), ['next' => 'The customer sends the form']);

            case 'wait_reply':
                $this->step($node, 'action', 'Waits up to '.$this->minutes((int) $node->wait_minutes).' for a reply');

                return $this->finish('waiting', null, ['kind' => 'reply', 'options' => [['id' => 'timeout', 'label' => 'No reply in time']]], $node->id);

            case 'time_delay':
                return $note('Would wait '.$this->seconds((int) $node->delay_seconds));

            case 'end_session':
                if (($text = $this->text($node->content_text)) !== '') {
                    $this->step($node, 'message', $text);
                }

                return $this->finish('completed');

            case 'search_product':
                $products = app(ProductSearch::class)->find(BotEngine::productQuery($node, $this->variables, $this->attrs) ?? $this->message,
                    min(max((int) ($node->search_limit ?? 5), 1), 10));
                if ($products->isEmpty()) {
                    return $note('No product matches', 'not_found');
                }
                $this->step($node, 'message', BotMessageService::productList($products, $this->text($node->content_text)));
                if (trim((string) $node->save_variable) !== '') {
                    $this->variables[trim($node->save_variable)] = $products->pluck('name')->implode(', ');
                }

                return 'found';

            case 'create_deal':
                return $note('Would create the deal “'.($this->text($node->deal_title) ?: 'Deal with the customer').'” worth '
                    .number_format(BotEngine::dealValue($this->text((string) $node->deal_value)), 2), 'created');

            case 'collect_payment':
            case 'collect_payment_creem':
                if ($node->payment_source === 'saved') {
                    return $note('Would send the saved payment request');
                }

                return $outcome('Would ask for the payment: '.$this->text($node->content_text),
                    ['paid' => 'The customer pays', 'expired' => 'The link expires', 'default' => "The request can't be sent"]);

            case 'webhook':
                $call = 'Would call '.($node->webhook_method ?: 'POST').' '.(parse_url((string) $node->webhook_url, PHP_URL_HOST) ?: 'the address');
                $statuses = array_values(array_filter((array) $node->webhook_expected_statuses));

                return $statuses ? $outcome($call, array_combine($statuses, array_map(fn ($s) => "Answers with {$s}", $statuses)) + ['default' => 'Anything else']) : $note($call);

            case 'set_tags':
                $this->tags = array_values(array_unique(array_merge($this->tags, array_filter($node->tags ?? [], 'is_string'))));

                return $note('Would add the tags '.implode(', ', $node->tags ?? []));

            case 'update_attribute':
                $done = [];
                foreach ($node->attribute_updates ?? [] as $u) {
                    $key = trim((string) ($u['attribute'] ?? ''));
                    if ($key === '') {
                        continue;
                    }
                    $value = $this->text((string) ($u['value'] ?? ''));
                    ($u['type'] ?? null) === 'variable' ? $this->variables[$key] = $value : $this->attrs[$key] = $value;
                    $done[] = "{$key} = {$value}";
                }

                return $note('Would save '.implode(', ', $done));

            case 'voice_say':
                $this->step($node, 'message', $this->text($node->content_text));

                return '';

            case 'voice_play':
                return $note('Plays '.(VoiceFlow::audio($node)['filename'] ?? 'the audio file'));

            case 'voice_menu':
                $options = VoiceFlow::options($node);
                $this->step($node, 'message', $this->text($node->content_text), array_map(fn ($o) => 'Press '.$o['key'].($o['label'] !== '' ? ': '.$o['label'] : ''), $options));

                return $this->finish('waiting', null, ['kind' => 'keys', 'options' => [
                    ...array_map(fn ($o) => ['id' => $o['key'], 'label' => $o['key'].($o['label'] !== '' ? ' · '.$o['label'] : '')], $options),
                    ['id' => VoiceFlow::NO_INPUT, 'label' => 'No key pressed'],
                ]], $node->id);

            case 'voice_digits':
            case 'voice_speech':
                $this->step($node, 'message', $this->text($node->content_text));

                return $this->finish('waiting', null, ['kind' => $node->node_type === 'voice_digits' ? 'keys' : 'reply', 'options' => [
                    ['id' => VoiceFlow::NO_INPUT, 'label' => $node->node_type === 'voice_digits' ? 'No keys pressed' : 'The caller says nothing'],
                ]], $node->id);

            case 'voice_transfer':
                return $outcome('Transfers the call to '.(VoiceFlow::number((string) VoiceFlow::settings($node)['number']) ?? 'a number'),
                    ['answered' => 'Somebody answers', VoiceFlow::NO_ANSWER => 'Nobody answers']);

            case 'voice_record':
                if (($prompt = $this->text($node->content_text)) !== '') {
                    $this->step($node, 'message', $prompt);
                }

                return $outcome('Records a voicemail of up to '.$this->seconds((int) VoiceFlow::settings($node)['max_length']), ['next' => 'The caller leaves a message']);

            case 'voice_hours':
                $hours = app(BusinessHoursService::class);
                $open = $hours->isWithinWorkingHours($hours->get(Tenant::idOrFail()));
                $this->step($node, 'branch', $open ? 'You are open now' : 'You are closed now');

                return $open ? VoiceFlow::OPEN : VoiceFlow::CLOSED;

            case 'voice_bot':
                $note('Hands the call to the voice bot');

                return $this->finish('handed_off');

            case 'voice_hangup':
                if (($text = $this->text($node->content_text)) !== '') {
                    $this->step($node, 'message', $text);
                }

                return $this->finish('completed');

            case 'trigger_chatbot':
                $note('Would start the other chatbot');

                return $this->finish('completed');

            case 'start-ai-agent':
                $note('Would hand the chat to the AI agent');

                return $this->finish('handed_off');

            default:
                return $note(match ($node->node_type) {
                    'assign_user' => $node->assigned_user_id === 'bot' ? 'Would unassign the chat' : 'Would assign the chat to a teammate',
                    'assign_team' => 'Would send the chat to a team',
                    'update_chat_status' => 'Would mark the chat '.$node->chat_status,
                    'subscribe' => 'Would opt the contact in to campaigns',
                    'unsubscribe' => 'Would opt the contact out of campaigns',
                    'notify_number' => 'Would alert your team on WhatsApp',
                    'google_sheet' => 'Would add a row to '.($node->spreadsheet_name ?: 'the spreadsheet'),
                    default => 'Would run this step',
                });
        }
    }

    /** What the caller did at a waiting voice step: a key, digits or words typed, or a picked outcome. */
    private function resumeVoice($node, ?string $message, ?string $outcome): array
    {
        $input = trim((string) ($outcome ?? $message));
        $strict = function (string $branch, string $otherwise) use ($node): array {
            $edge = $this->outgoing($node->id)->first(fn ($e) => (string) ($e['condition_value'] ?? '') === $branch);
            if ($edge) {
                return $this->walk($edge['target_node_id']);
            }
            $this->step($node, 'note', $otherwise);

            return $this->finish('completed');
        };
        $silent = $input === '' || $input === VoiceFlow::NO_INPUT;

        switch ($node->node_type) {
            case 'voice_menu':
                if ($silent) {
                    return $strict(VoiceFlow::NO_INPUT, 'Nobody pressed a key. After asking again, the call ends.');
                }
                $key = mb_substr($input, 0, 1);
                if (in_array($key, array_column(VoiceFlow::options($node), 'key'), true)) {
                    return $strict($key, 'Option '.$key.' is not connected, so the call ends.');
                }
                if ($this->outgoing($node->id)->contains(fn ($e) => ($e['condition_value'] ?? '') === VoiceFlow::INVALID)) {
                    return $strict(VoiceFlow::INVALID, '');
                }
                $this->step($node, 'note', "$key is not one of the options, so the menu is read again.");

                return $this->visit($node);

            case 'voice_digits':
            case 'voice_speech':
                $value = $node->node_type === 'voice_digits' ? (string) preg_replace('/[^0-9*#]/', '', $input) : $input;
                if ($silent || $value === '') {
                    return $strict(VoiceFlow::NO_INPUT, 'Nothing came in. After asking again, the call ends.');
                }
                $this->remember(trim((string) $node->save_variable), mb_substr($value, 0, $node->node_type === 'voice_digits' ? 20 : 1000));

                return $strict('', 'The flow ends here, so the call ends.');

            case 'voice_transfer':
                if ($outcome === 'answered') {
                    $this->step($node, 'note', 'The caller talks with your colleague, then the call ends.');

                    return $this->finish('completed');
                }

                return $strict(VoiceFlow::NO_ANSWER, 'Nobody answered, so the caller hears an apology and the call ends.');

            default:
                return $strict('', 'The flow ends here, so the call ends.');
        }
    }

    private function follow($node, ?string $branch, bool $optional = false): array
    {
        // Options wired before they had a path of their own all share the plain output.
        if ($optional && $branch !== null && ! $this->outgoing($node->id)->contains(fn ($e) => str_starts_with((string) ($e['condition_value'] ?? ''), 'opt_'))) {
            $branch = null;
        }
        $next = $this->target($node->id, $branch);

        return $next === null ? $this->finish('completed') : $this->walk($next);
    }

    private function outgoing(string $nodeId): Collection
    {
        return $this->edges->where('source_node_id', $nodeId)->values();
    }

    private function target(string $nodeId, ?string $branch): ?string
    {
        $edges = $this->outgoing($nodeId);
        $edge = $branch === null ? $edges->first()
            : ($edges->first(fn ($e) => ($e['condition_value'] ?? null) === $branch) ?? $edges->first(fn ($e) => in_array($e['condition_value'] ?? null, [null, '', 'default'], true)));

        return $edge['target_node_id'] ?? null;
    }

    private function elseBranchFollows(string $nodeId): bool
    {
        $next = $this->nodes->get((string) $this->target($nodeId, null));

        return $next?->node_type === 'condition'
            && $this->outgoing($next->id)->contains(fn ($e) => in_array($e['condition_value'] ?? null, [null, '', 'default'], true));
    }

    /** @return string[] */
    private function optionsOf($node): array
    {
        if ($node->node_type === 'message') {
            return array_values(array_filter($node->buttons ?? [], fn ($b) => is_string($b) && trim($b) !== ''));
        }
        if ($node->node_type !== 'question' || strtolower((string) ($node->input_type ?: 'text')) === 'text') {
            return [];
        }
        $chat = new Conversation;
        $chat->business_id = Tenant::idOrFail();

        return $this->engine->questionChoices($node, $this->variables, $chat);
    }

    private function wait($node, array $options): array
    {
        return $this->finish('waiting', null, ['kind' => 'reply', 'options' => array_map(fn ($o) => ['id' => null, 'label' => $o], $options)], $node->id);
    }

    private function finish(string $status, ?string $error = null, ?array $waiting = null, ?string $nodeId = null): array
    {
        return [
            'steps' => $this->steps, 'status' => $status, 'error' => $error, 'waiting' => $waiting,
            'state' => $nodeId === null ? null : [
                'node_id' => $nodeId, 'variables' => (object) $this->variables, 'attributes' => (object) $this->attrs,
                'tags' => $this->tags, 'last_message' => $this->message,
            ],
            'variables' => (object) array_filter($this->variables, fn ($k) => ! str_starts_with((string) $k, '__'), ARRAY_FILTER_USE_KEY),
        ];
    }

    private function step($node, string $kind, string $text, array $options = []): void
    {
        $this->steps[] = ['node_id' => $node->id, 'node_type' => $node->node_type, 'kind' => $kind, 'text' => $text, 'options' => $options];
    }

    private function remember(string $key, string $value): void
    {
        if ($key !== '') {
            $this->variables[$key] = $value;
            $this->attrs[$key] = $value;
        }
    }

    private function text(?string $template): string
    {
        return trim(BotText::render((string) $template, $this->variables, $this->attrs));
    }

    private function minutes(int $m): string
    {
        return $m >= 60 && $m % 60 === 0 ? ($m === 60 ? '1 hour' : ($m / 60).' hours') : ($m === 1 ? '1 minute' : "{$m} minutes");
    }

    private function seconds(int $s): string
    {
        return $s >= 60 && $s % 60 === 0 ? $this->minutes(intdiv($s, 60)) : ($s === 1 ? '1 second' : "{$s} seconds");
    }

    /** @return array<string, string> */
    private function strings(mixed $map): array
    {
        return array_map('strval', array_filter(is_array($map) ? $map : [], 'is_scalar'));
    }

    /** @return string[] */
    private function tagsOf(?Contact $contact): array
    {
        if (! $contact) {
            return [];
        }

        return $contact->tags->pluck('name')
            ->merge(Conversation::where('contact_id', $contact->id)->with('tags')->get()->flatMap(fn (Conversation $c) => $c->tags->pluck('name')))
            ->unique()->values()->all();
    }
}
