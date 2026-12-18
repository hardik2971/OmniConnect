<?php

namespace App\Services\Contacts;

use App\Models\Appointment;
use App\Models\CampaignContact;
use App\Models\Contact;
use App\Models\ContactNote;
use App\Models\Conversation;
use App\Models\Deal;
use App\Models\Message;
use App\Models\Order;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/** One timeline for a contact: notes, deals, appointments, chat assignment and status changes, campaigns and orders. */
class ContactActivityService
{
    public const PAGE = 30;

    /**
     * Newest first. Pass the last item's "at" as $before to get older items.
     *
     * @return array{items: array, next_before: ?string}
     */
    public function feed(Contact $contact, ?Carbon $before, ?User $user = null): array
    {
        $limit = self::PAGE + 1;
        $take = fn ($query, string $column) => $query->when($before, fn ($q) => $q->where($column, '<', $before))->orderByDesc($column)->limit($limit)->get();

        $items = collect()
            ->concat($take(ContactNote::with('user:id,name')->where('contact_id', $contact->id), 'created_at')
                ->map(fn (ContactNote $n) => $this->item('note', $n->id, $n->created_at, 'Note', $n->body, $n->user?->name)))
            ->concat($take(Deal::with('stage:id,name')->where('contact_id', $contact->id), 'created_at')
                ->map(fn (Deal $d) => $this->item('deal', $d->id, $d->created_at, 'Deal created: '.$d->title, 'Now in '.$d->stage?->name)))
            ->concat($take(Appointment::with(['staff:id,name', 'link:id,name'])->where('contact_id', $contact->id), 'created_at')
                ->map(fn (Appointment $a) => $this->item('appointment', $a->id, $a->created_at, 'Appointment booked: '.($a->link?->name ?? 'Appointment'),
                    $a->starts_at->copy()->timezone($a->timezone)->format('D j M Y, g:i A').($a->staff ? ' with '.$a->staff->name : ''))))
            ->concat($take(CampaignContact::with('campaign:id,name')->where('contact_id', $contact->id)->whereNotNull('sent_at'), 'sent_at')
                ->map(fn (CampaignContact $c) => $this->item('campaign', $c->id, $c->sent_at, 'Campaign sent: '.$c->campaign?->name, ucfirst($c->status))))
            ->concat($take(Order::where('contact_id', $contact->id), 'created_at')
                ->map(fn (Order $o) => $this->item('order', $o->id, $o->created_at, 'Order placed', trim($o->currency.' '.$o->total_amount).' · '.$o->status)))
            ->concat($this->chatEvents($contact, $take, $user));

        $page = $items->sortByDesc('at')->values();
        $more = $page->count() > self::PAGE;
        $page = $page->take(self::PAGE);

        return ['items' => $page->all(), 'next_before' => $more ? $page->last()['at'] : null];
    }

    /** Chat events only from the chats $user may open (a teammate limited to some channels). */
    private function chatEvents(Contact $contact, callable $take, ?User $user): Collection
    {
        $ids = Conversation::where('contact_id', $contact->id)->accessibleBy($user)->pluck('id');

        return $take(Message::whereIn('conversation_id', $ids)->where('type', 'system'), 'created_at')
            ->map(function (Message $m) {
                $a = $m->payload['activity'] ?? [];
                $title = match ($a['kind'] ?? null) {
                    'init' => 'Chat started',
                    'assign' => 'Chat assigned to '.($a['to'] ?? 'nobody'),
                    'status' => 'Chat marked '.($a['to'] ?? ''),
                    default => null,
                };

                return $title ? $this->item('chat', $m->id, $m->created_at, $title, null, $a['by'] ?? null) : null;
            })->filter()->values();
    }

    private function item(string $type, string $id, Carbon $at, string $title, ?string $detail = null, ?string $by = null): array
    {
        return ['id' => $id, 'type' => $type, 'at' => $at->toIso8601ZuluString(), 'title' => $title, 'detail' => $detail, 'by' => $by];
    }
}
