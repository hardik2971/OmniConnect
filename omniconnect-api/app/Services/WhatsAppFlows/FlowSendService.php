<?php

namespace App\Services\WhatsAppFlows;

use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use App\Models\WhatsappFlow;
use App\Services\Inbox\OutboundMessageService;
use Illuminate\Support\Str;

/** Sends a published WhatsApp form into a chat. */
class FlowSendService
{
    public function __construct(private OutboundMessageService $outbound) {}

    public function send(Conversation $c, WhatsappFlow $flow, array $data, User $sender, bool $test = false): Message
    {
        $text = fn (string $key) => ($v = trim((string) ($data[$key] ?? ''))) !== '' ? $v : null;

        return $this->outbound->sendInteractive($c, array_filter([
            'type' => 'flow',
            'body' => ['text' => $text('body') ?? $flow->name],
            'footer' => $text('footer') ? ['text' => $text('footer')] : null,
            'action' => ['name' => 'flow', 'parameters' => [
                'flow_message_version' => '3',
                'flow_token' => ($test ? 'test.' : 'inbox.').$flow->id.'.'.Str::uuid(),
                'flow_id' => $flow->meta_flow_id,
                'flow_cta' => $text('button_text') ?? 'Open form',
                'flow_action' => 'navigate',
                'flow_action_payload' => ['screen' => $flow->meta_entry_screen_id ?: 'SCREEN_A'],
            ]],
        ]), $sender, 'user');
    }
}
