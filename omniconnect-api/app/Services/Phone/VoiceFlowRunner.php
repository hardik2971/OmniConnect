<?php

namespace App\Services\Phone;

use App\Enums\Role;
use App\Models\BotEdge;
use App\Models\BotFlow;
use App\Models\BotMedia;
use App\Models\BotNode;
use App\Models\BusinessUser;
use App\Models\PhoneCall;
use App\Models\PhoneLine;
use App\Models\VoiceBot;
use App\Services\Bot\BotRules;
use App\Services\Bot\BotText;
use App\Services\Inbox\BusinessHoursService;
use App\Services\Notifications\NotificationService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;

/**
 * Runs a voice flow on a phone call. Twilio asks what to do; we run the steps that need no answer (say, play,
 * conditions…) and stop at the first one that waits (a menu, a question, a transfer, a recording) with TwiML that
 * brings Twilio back to `calls/{call}/flow`. Where the call is, its variables and the path it took are kept on
 * the call (flow_state).
 */
class VoiceFlowRunner
{
    /** Steps one call may take in all; past this the flow is going round in circles. */
    public const MAX_STEPS = 150;

    /** Steps in one answer to Twilio without waiting for the caller. */
    private const MAX_HOPS = 40;

    private const HISTORY = 100;

    public function __construct(private BusinessHoursService $hours) {}

    /** The first answer to an incoming call. `$before` is TwiML that goes first (starting a recording). */
    public function start(PhoneLine $line, PhoneCall $call, BotFlow $flow, string $before = ''): string
    {
        $state = $call->flow_state;
        // Twilio can ask twice about the same call: repeat where it is instead of starting over.
        if (is_array($state) && ($state['waiting'] ?? null) && ($node = BotNode::where('flow_id', $flow->id)->find($state['waiting']))) {
            return $this->guard($call, fn () => PhoneCallService::xml($before.$this->ask($line, $call, $flow, $node, $state)));
        }
        $start = BotNode::where('flow_id', $flow->id)->where('is_start_node', true)->first() ?? BotNode::where('flow_id', $flow->id)->orderBy('created_at')->first();
        $state = ['waiting' => null, 'vars' => [], 'steps' => 0, 'retries' => [], 'history' => [], 'digits' => ''];
        $call->forceFill(['bot_flow_id' => $flow->id, 'flow_state' => $state])->save();

        return $this->guard($call, fn () => PhoneCallService::xml($before.$this->run($line, $call, $flow, $start?->id, $state)));
    }

    /** Twilio comes back after a waiting step: keys pressed, words heard, the end of a transfer or a recording. */
    public function resume(PhoneLine $line, PhoneCall $call, array $p): string
    {
        $lock = Cache::lock('phone-flow:'.$call->id, 20);
        if (! $lock->get()) {
            return PhoneCallService::xml('<Pause length="3"/><Redirect method="POST">'.self::e(PhoneLineService::url($line, "calls/{$call->id}/flow")).'</Redirect>');
        }
        try {
            $call->refresh();
            $flow = $call->flow;
            $state = $call->flow_state;
            $node = $flow && is_array($state) && ($state['waiting'] ?? null) ? BotNode::where('flow_id', $flow->id)->find($state['waiting']) : null;
            if (! $call->isOpen() || ! $node) {
                return PhoneCallService::xml('<Hangup/>');
            }

            return $this->guard($call, fn () => PhoneCallService::xml($this->answer($line, $call, $flow, $node, $state, $p)));
        } finally {
            $lock->release();
        }
    }

    /** Twilio's report about a voicemail recorded in the flow. */
    public function voicemail(PhoneCall $call, array $p): void
    {
        if ($call->voicemail_status === 'deleted') {
            return;
        }
        $patch = match ((string) ($p['RecordingStatus'] ?? '')) {
            'completed' => ['voicemail_status' => 'completed', 'voicemail_sid' => mb_substr((string) ($p['RecordingSid'] ?? ''), 0, 64) ?: null,
                'voicemail_seconds' => min(max((int) ($p['RecordingDuration'] ?? 0), 0), 86400)],
            'absent' => ['voicemail_status' => 'absent', 'voicemail_sid' => null],
            'failed' => ['voicemail_status' => 'failed', 'voicemail_sid' => null],
            default => null,
        };
        if ($patch) {
            $first = $patch['voicemail_status'] === 'completed' && $call->voicemail_status !== 'completed'; // Twilio may report twice
            $call->update($patch);
            if ($first) {
                $this->notifyVoicemail($call);
            }
        }
    }

    /** Roles that may open phone calls (GET /phone/calls), besides owners and administrators. */
    private const CALL_VIEWERS = ['operator', 'dashboard_viewer', 'automation_manager', 'broadcast_manager'];

    /**
     * Tells the people the line rings (its forward_user_ids) that a caller left a voicemail, with a link to the call;
     * owners and administrators when the line names no one (or no one who may open calls). Never breaks the webhook.
     */
    private function notifyVoicemail(PhoneCall $call): void
    {
        try {
            $line = $call->line;
            $members = BusinessUser::where('business_id', $call->business_id)->where('is_active', true)->whereNotNull('accepted_at')->get();
            $chosen = (array) ($line?->setting('forward_user_ids', []) ?? []);
            $targets = $members->filter(fn (BusinessUser $m) => in_array($m->user_id, $chosen, true)
                && array_intersect((array) $m->roles, [...Role::superRoles(), ...self::CALL_VIEWERS]))->pluck('user_id')->values()->all();
            if (! $targets) {
                $targets = $members->filter(fn (BusinessUser $m) => array_intersect((array) $m->roles, Role::superRoles()))->pluck('user_id')->values()->all();
            }
            if (! $targets) {
                return;
            }
            $who = $call->contact?->name ?: ($call->otherNumber() ?: 'A caller');
            $seconds = (int) $call->voicemail_seconds;
            app(NotificationService::class)->notify($call->business_id, $targets, 'call', 'New voicemail',
                $who.' left a voicemail'.($line ? ' on '.$line->name : '').($seconds > 0 ? ' ('.$seconds.'s)' : '').'.',
                ['phone_call_id' => $call->id, 'link' => '/calling/phone?call='.$call->id]);
        } catch (\Throwable $e) {
            Log::warning('Voicemail notification failed', ['phone_call_id' => $call->id, 'error' => $e->getMessage()]);
        }
    }

    /** What the caller did at the waiting step decides the branch. */
    private function answer(PhoneLine $line, PhoneCall $call, BotFlow $flow, BotNode $node, array $state, array $p): string
    {
        $s = VoiceFlow::settings($node);
        $state['waiting'] = null;
        $retry = function (string $phrase) use ($line, $call, $flow, $node, &$state, $s): ?string {
            $tries = (int) ($state['retries'][$node->id] ?? 0);
            if ($tries >= (int) $s['retries']) {
                return null;
            }
            $state['retries'][$node->id] = $tries + 1;
            $custom = trim((string) $s[$phrase === 'invalid' ? 'invalid_text' : 'no_input_text']);
            $voice = VoiceFlow::voiceOf($node, $flow);

            return $this->say($voice, $custom !== '' ? $this->words($custom, $call, $state) : Voices::phrase(Voices::language($voice), $phrase))
                .$this->ask($line, $call, $flow, $node, $state);
        };

        switch ($node->node_type) {
            case 'voice_menu':
                $pressed = mb_substr((string) ($p['Digits'] ?? ''), 0, 1);
                $this->note($state, $node, $pressed !== '' ? $pressed : null);
                if ($pressed !== '' && in_array($pressed, array_column(VoiceFlow::options($node), 'key'), true)) {
                    unset($state['retries'][$node->id]);

                    return $this->run($line, $call, $flow, $this->target($node, $pressed, true), $state);
                }
                $branch = $pressed === '' ? VoiceFlow::NO_INPUT : VoiceFlow::INVALID;
                if ($again = $retry($branch === VoiceFlow::NO_INPUT ? 'no_input' : 'invalid')) {
                    $this->save($call, $state, $node->id);

                    return $again;
                }

                return $this->branchOrBye($line, $call, $flow, $node, $branch, $state);

            case 'voice_digits':
            case 'voice_speech':
                $value = $node->node_type === 'voice_digits'
                    ? (string) preg_replace('/[^0-9*#]/', '', (string) ($p['Digits'] ?? ''))
                    : mb_substr(trim((string) ($p['SpeechResult'] ?? '')), 0, 1000);
                $value = mb_substr($value, 0, $node->node_type === 'voice_digits' ? 20 : 1000);
                $this->note($state, $node, $value !== '' ? $value : null);
                if ($value === '') {
                    if ($again = $retry('no_input')) {
                        $this->save($call, $state, $node->id);

                        return $again;
                    }

                    return $this->branchOrBye($line, $call, $flow, $node, VoiceFlow::NO_INPUT, $state);
                }
                unset($state['retries'][$node->id]);
                $key = trim((string) $node->save_variable);
                if ($key !== '') {
                    $state['vars'][$key] = $value;
                }
                if ($node->node_type === 'voice_speech') {
                    $this->turn($call, 'caller', $value);
                }

                return $this->run($line, $call, $flow, $this->target($node, null, true), $state);

            case 'voice_transfer':
                $status = (string) ($p['DialCallStatus'] ?? '');
                $this->note($state, $node, null, $status ?: null);
                if ($status === 'completed' || $status === 'answered') {
                    $call->update(['end_reason' => 'transferred']);
                    $this->save($call, $state, null);

                    return '<Hangup/>';
                }

                $call->update(['end_reason' => null]);

                return $this->branchOrBye($line, $call, $flow, $node, VoiceFlow::NO_ANSWER, $state, 'transfer_missed', 'transfer_missed');

            case 'voice_record':
                $this->note($state, $node, null, ((int) ($p['RecordingDuration'] ?? 0)) > 0 ? 'recorded' : 'nothing');

                return $this->run($line, $call, $flow, $this->target($node, null, true), $state);
        }

        return $this->run($line, $call, $flow, $this->target($node, null, true), $state);
    }

    /** Runs steps from $nodeId until one waits or the flow ends. Returns the TwiML (without <Response>). */
    private function run(PhoneLine $line, PhoneCall $call, BotFlow $flow, ?string $nodeId, array $state): string
    {
        $out = '';
        for ($hops = 0; $nodeId !== null; $hops++) {
            $node = BotNode::where('flow_id', $flow->id)->find($nodeId);
            if (! $node) {
                break;
            }
            if ($hops >= self::MAX_HOPS || ++$state['steps'] > self::MAX_STEPS) {
                Log::warning('[Phone] voice flow stopped: too many steps', ['phone_call_id' => $call->id, 'bot_flow_id' => $flow->id]);
                $this->note($state, $node, null, 'too_many_steps');

                return $out.$this->bye($call, $flow, $node, $state, 'trouble', 'flow_loop');
            }
            $voice = VoiceFlow::voiceOf($node, $flow);
            $s = VoiceFlow::settings($node);
            $next = null;
            $branch = null;

            switch ($node->node_type) {
                case 'voice_say':
                    $text = $this->words((string) $node->content_text, $call, $state);
                    $this->turn($call, 'bot', $text);
                    $out .= $this->say($voice, $text);
                    break;

                case 'voice_play':
                    $audio = VoiceFlow::audio($node);
                    $media = $audio ? BotMedia::where('flow_id', $flow->id)->find($audio['bot_media_id']) : null;
                    if ($media) {
                        $out .= '<Play>'.self::e(self::audioUrl($line, $media)).'</Play>';
                    }
                    break;

                case 'voice_hours':
                    $branch = $this->hours->isWithinWorkingHours($this->hours->get($call->business_id)) ? VoiceFlow::OPEN : VoiceFlow::CLOSED;
                    break;

                case 'condition':
                    $index = BotRules::match($node->conditions ?? [], $state['vars'], $this->attributes($call, $state), []);
                    $branch = (string) $index;
                    break;

                case 'update_attribute':
                    $this->update($call, $node, $state);
                    break;

                case 'voice_bot':
                    $bot = $s['voice_bot_id'] ? VoiceBot::find($s['voice_bot_id']) : null;
                    $this->note($state, $node, null, $bot ? 'handed_over' : 'no_bot');
                    if (! $bot?->is_active) {
                        return $out.$this->bye($call, $flow, $node, $state, 'trouble', 'trouble');
                    }
                    $this->save($call, $state, null);

                    return $out.app(PhoneCallService::class)->handOver($line, $call, $bot);

                case 'voice_hangup':
                    $text = $this->words((string) $node->content_text, $call, $state);
                    $this->note($state, $node);
                    if ($text !== '') {
                        $this->turn($call, 'bot', $text);
                    }
                    $call->update(['end_reason' => $call->end_reason ?? 'goodbye']);
                    $this->save($call, $state, null);

                    return $out.($text !== '' ? $this->say($voice, $text) : '').'<Hangup/>';

                default:
                    if (in_array($node->node_type, VoiceFlow::WAITING, true)) {
                        $this->save($call, $state, $node->id);
                        if (in_array($node->node_type, ['voice_menu', 'voice_digits', 'voice_speech'], true) && trim((string) $node->content_text) !== '') {
                            $this->turn($call, 'bot', $this->words((string) $node->content_text, $call, $state));
                        }

                        return $out.$this->ask($line, $call, $flow, $node, $state);
                    }
                    // A chat step that has no meaning on a call: go on.
            }
            if (! in_array($node->node_type, ['voice_hangup', 'voice_bot'], true)) {
                $this->note($state, $node, null, $branch);
            }
            $next = $branch !== null ? $this->target($node, $branch) : $this->target($node, null);
            $nodeId = $next;
        }
        // The flow ran out of steps: the call ends.
        $call->update(['end_reason' => $call->end_reason ?? 'goodbye']);
        $this->save($call, $state, null);

        return $out.'<Hangup/>';
    }

    /** The TwiML of a waiting step. */
    private function ask(PhoneLine $line, PhoneCall $call, BotFlow $flow, BotNode $node, array $state): string
    {
        $s = VoiceFlow::settings($node);
        $voice = VoiceFlow::voiceOf($node, $flow);
        $language = Voices::language($voice);
        $action = 'method="POST" action="'.self::e(PhoneLineService::url($line, "calls/{$call->id}/flow")).'"';
        $prompt = trim((string) $node->content_text) !== '' ? $this->say($voice, $this->words((string) $node->content_text, $call, $state)) : '';
        $timeout = (int) $s['timeout'];

        return match ($node->node_type) {
            // finishOnKey="" lets # and * be options of their own.
            'voice_menu' => '<Gather input="dtmf" numDigits="1" finishOnKey="" timeout="'.$timeout.'" actionOnEmptyResult="true" '.$action.'>'.$prompt.'</Gather>',
            'voice_digits' => '<Gather input="dtmf" numDigits="'.(int) $s['max_digits'].'" finishOnKey="'.self::e((string) $s['finish_on_key']).'" timeout="'.$timeout
                .'" actionOnEmptyResult="true" '.$action.'>'.$prompt.'</Gather>',
            'voice_speech' => '<Gather input="speech" speechTimeout="auto" timeout="'.$timeout.'" language="'.self::e($language).'" actionOnEmptyResult="true" '.$action.'>'.$prompt.'</Gather>',
            'voice_record' => $prompt.'<Record maxLength="'.(int) $s['max_length'].'" timeout="5" playBeep="'.($s['beep'] ? 'true' : 'false').'" '.$action
                .' recordingStatusCallbackMethod="POST" recordingStatusCallbackEvent="completed absent" recordingStatusCallback="'
                .self::e(PhoneLineService::url($line, "calls/{$call->id}/voicemail")).'"/>',
            'voice_transfer' => $this->dial($call, $line, $s, $action),
            default => '<Hangup/>',
        };
    }

    private function dial(PhoneCall $call, PhoneLine $line, array $s, string $action): string
    {
        $to = VoiceFlow::number((string) $s['number']);
        if (! $to) {
            return '<Hangup/>';
        }
        // The caller's own number is shown only when it is a real number; otherwise ours.
        $callerId = $s['caller_id'] === 'caller' && VoiceFlow::number($call->from_number) ? $call->from_number : $line->number;
        $call->update(['end_reason' => 'transferred']);

        return '<Dial timeout="'.(int) $s['dial_timeout'].'" callerId="'.self::e($callerId).'" '.$action.'><Number>'.self::e($to).'</Number></Dial>';
    }

    /** Follow $branch if it is wired; otherwise apologise and hang up. */
    private function branchOrBye(PhoneLine $line, PhoneCall $call, BotFlow $flow, BotNode $node, string $branch, array $state, string $phrase = 'goodbye', string $reason = 'goodbye'): string
    {
        $next = $this->target($node, $branch, true);

        return $next ? $this->run($line, $call, $flow, $next, $state) : $this->bye($call, $flow, $node, $state, $phrase, $reason);
    }

    private function bye(PhoneCall $call, BotFlow $flow, BotNode $node, array $state, string $phrase, string $reason): string
    {
        $voice = VoiceFlow::voiceOf($node, $flow);
        $text = Voices::phrase(Voices::language($voice), $phrase);
        $this->turn($call, 'bot', $text);
        $call->update(['end_reason' => $reason]);
        $this->save($call, $state, null);

        return $this->say($voice, $text).'<Hangup/>';
    }

    /**
     * The next step on $branch. Without $strict a missing branch falls back to the plain output, like chat flows.
     */
    private function target(BotNode $node, ?string $branch, bool $strict = false): ?string
    {
        $edges = BotEdge::where('source_node_id', $node->id)->orderBy('sort_order')->orderBy('created_at')->get();
        $plain = fn (BotEdge $e) => in_array($e->condition_value, [null, '', 'default'], true);
        if ($branch === null) {
            return ($edges->first($plain) ?? ($strict ? null : $edges->first()))?->target_node_id;
        }
        $edge = $edges->first(fn (BotEdge $e) => (string) $e->condition_value === $branch) ?? ($strict ? null : $edges->first($plain));

        return $edge?->target_node_id;
    }

    /** Errors never leave the caller in silence: they hear an apology and the call ends. */
    private function guard(PhoneCall $call, callable $do): string
    {
        try {
            return $do();
        } catch (\Throwable $e) {
            Log::error('[Phone] voice flow failed', ['phone_call_id' => $call->id, 'error' => $e->getMessage()]);
            $call->update(['end_reason' => 'trouble']);

            return PhoneCallService::xml($this->say(VoiceFlow::DEFAULT_VOICE, Voices::phrase('en-US', 'trouble')).'<Hangup/>');
        }
    }

    private function save(PhoneCall $call, array &$state, ?string $waiting): void
    {
        $state['waiting'] = $waiting;
        $call->forceFill(['flow_state' => $state])->save();
    }

    /** Adds the step to the path the call took; `$input` is what the caller pressed or said. */
    private function note(array &$state, BotNode $node, ?string $input = null, ?string $result = null): void
    {
        $state['history'][] = array_filter(['node_id' => $node->id, 'type' => $node->node_type, 'label' => trim((string) $node->label) ?: VoiceFlow::label($node->node_type),
            'input' => $node->node_type === 'voice_speech' && $input !== null ? mb_substr($input, 0, 200) : $input, 'result' => $result, 'at' => now()->toIso8601String()], fn ($v) => $v !== null);
        $state['history'] = array_slice($state['history'], -self::HISTORY);
        if ($input !== null && in_array($node->node_type, ['voice_menu', 'voice_digits'], true)) {
            $state['digits'] = mb_substr(($state['digits'] ?? '').$input, -100);
        }
    }

    private function update(PhoneCall $call, BotNode $node, array &$state): void
    {
        $contact = $call->contact;
        $attrs = (array) ($contact?->attributes ?? []);
        foreach ($node->attribute_updates ?? [] as $u) {
            $key = trim((string) ($u['attribute'] ?? ''));
            if ($key === '') {
                continue;
            }
            $value = $this->words((string) ($u['value'] ?? ''), $call, $state);
            if (($u['type'] ?? null) === 'variable' || ! $contact) {
                $state['vars'][$key] = $value;
            } else {
                $attrs[$key] = $value;
            }
        }
        if ($contact && $attrs !== (array) ($contact->attributes ?? [])) {
            $contact->update(['attributes' => $attrs]);
        }
    }

    private function attributes(PhoneCall $call, array $state): array
    {
        return BotText::contactAttributes($call->contact) + ['caller' => $call->from_number, 'digits' => (string) ($state['digits'] ?? '')];
    }

    private function words(string $text, PhoneCall $call, array $state): string
    {
        $text = BotText::render($text, $state['vars'] ?? [], $this->attributes($call, $state));

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    private function turn(PhoneCall $call, string $speaker, string $text): void
    {
        if ($text === '') {
            return;
        }
        $call->turns()->create(['position' => (int) $call->turns()->reorder()->max('position') + 1, 'speaker' => $speaker, 'text' => mb_substr($text, 0, 2000), 'is_ai' => false]);
    }

    private function say(string $voice, string $text): string
    {
        return $text === '' ? '' : '<Say voice="'.self::e($voice).'" language="'.self::e(Voices::language($voice)).'">'.self::e($text).'</Say>';
    }

    /** A short-lived signed address Twilio can fetch the audio file from. */
    public static function audioUrl(PhoneLine $line, BotMedia $media): string
    {
        return rtrim((string) config('app.url'), '/').URL::temporarySignedRoute('phone.audio', now()->addHours(6), ['line' => $line->id, 'media' => $media->id], false);
    }

    private static function e(string $v): string
    {
        return htmlspecialchars($v, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
