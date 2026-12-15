<?php

namespace App\Services\Bot;

use App\Models\BotMedia;
use App\Models\Business;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\MediaUpload;
use App\Models\Message;
use App\Models\MessageTemplate;
use App\Models\Product;
use App\Services\Channels\ChannelSender;
use App\Services\Commerce\ProductSearch;
use App\Services\Inbox\OutboundMessageService;
use App\Services\WhatsApp\WhatsAppCloudService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Outbound messages sent by the bot engine. Text / interactive / template go through the
 * core OutboundMessageService (persisted + shown in the inbox, sender_type `bot`); bot media
 * is sent by public link through WhatsAppCloudService and persisted here.
 */
class BotMessageService
{
    public function __construct(
        private OutboundMessageService $outbound,
        private WhatsAppCloudService $whatsApp,
    ) {}

    /** Reply buttons allow 20 characters and list rows 24 — which one depends on the option count. */
    public static function capOptionTitle(string $title, int $optionCount): string
    {
        return mb_substr(trim($title), 0, $optionCount <= 3 ? 20 : 24);
    }

    /** Meta `interactive` object: ≤3 options → reply buttons, 4..10 → a list. Ids are `opt_N` (1-based). */
    public static function buildInteractive(string $body, array $options): array
    {
        $valid = array_slice(array_values(array_filter($options, fn ($b) => is_string($b) && trim($b) !== '')), 0, 10);
        $text = mb_substr(trim($body), 0, 1024);

        if (count($valid) <= 3) {
            return [
                'type' => 'button',
                'body' => ['text' => $text],
                'action' => ['buttons' => array_map(fn ($title, $i) => [
                    'type' => 'reply',
                    'reply' => ['id' => 'opt_'.($i + 1), 'title' => self::capOptionTitle($title, count($valid))],
                ], $valid, array_keys($valid))],
            ];
        }

        return [
            'type' => 'list',
            'body' => ['text' => $text],
            'action' => [
                'button' => 'View Options',
                'sections' => [[
                    'title' => 'Options',
                    'rows' => array_map(fn ($title, $i) => [
                        'id' => 'opt_'.($i + 1), 'title' => self::capOptionTitle($title, count($valid)),
                    ], $valid, array_keys($valid)),
                ]],
            ],
        ];
    }

    /** Send text, or text + reply buttons / list when $options is non-empty. */
    public function sendText(Conversation $conversation, string $body, ?array $options = null, bool $claimForBot = true): ?Message
    {
        $options = array_values(array_filter($options ?? [], fn ($b) => is_string($b) && trim($b) !== ''));

        if ($options) {
            if (mb_strlen($body) > 1024) {
                // Interactive bodies are capped at 1024 chars: send the copy on its own, then the options.
                $first = $this->outbound->sendText($conversation, $body, null, 'bot');
                $second = $this->outbound->sendInteractive($conversation, self::buildInteractive('Choose an option:', $options), null, 'bot');
                $message = $first->status !== 'failed' ? $first : $second;
            } else {
                $message = $this->outbound->sendInteractive($conversation, self::buildInteractive($body !== '' ? $body : ' ', $options), null, 'bot');
            }
        } else {
            $message = $this->outbound->sendText($conversation, $body !== '' ? $body : ' ', null, 'bot');
        }

        $this->touch($conversation, $claimForBot);

        return $message;
    }

    public function sendInteractive(Conversation $conversation, array $interactive): ?Message
    {
        $message = $this->outbound->sendInteractive($conversation, $interactive, null, 'bot');
        $this->touch($conversation, true);

        return $message;
    }

    public function sendTemplate(Conversation $conversation, MessageTemplate $template, array $components = []): ?Message
    {
        $message = $this->outbound->sendTemplate($conversation, $template, $components, null, 'bot');
        $this->touch($conversation, true);

        return $message;
    }

    /**
     * Send one bot media file (by public link) with an optional caption. Persists a MediaUpload
     * + Message row; a Meta error marks the message failed instead of throwing.
     */
    public function sendMedia(Conversation $conversation, string $sysFilename, string $type, ?string $caption = null, ?string $displayName = null): ?Message
    {
        $business = Business::find($conversation->business_id);
        $contact = Contact::withoutGlobalScope('business')->find($conversation->contact_id);
        if (! $business || ! $contact) {
            return null;
        }

        $path = BotMedia::pathFor($sysFilename);
        $disk = Storage::disk('public');
        $url = $disk->url($path);
        $metaType = in_array($type, ['image', 'video', 'document'], true) ? $type : 'document';

        $upload = new MediaUpload([
            'disk' => 'public', 'path' => $path, 'url' => $url, 'original_name' => $displayName ?: $sysFilename,
            'mime_type' => $disk->exists($path) ? $disk->mimeType($path) : null, 'media_type' => $metaType,
            'size' => $disk->exists($path) ? $disk->size($path) : 0,
        ]);
        $upload->business_id = $conversation->business_id;
        $upload->save();

        $message = new Message([
            'conversation_id' => $conversation->id, 'direction' => 'outbound', 'type' => $metaType,
            'text' => $caption !== '' ? $caption : null, 'media_id' => $upload->id, 'sender_type' => 'bot', 'status' => 'pending',
            'payload' => ['link' => $url, 'caption' => $caption, 'filename' => $displayName],
        ]);
        $message->business_id = $conversation->business_id;
        $message->save();

        try {
            if (! $disk->exists($path)) {
                throw new \RuntimeException('Bot media file missing or unreadable');
            }
            $result = ! $conversation->isWhatsapp() ? app(ChannelSender::class)->deliver($conversation, $message) : $this->whatsApp->sendMedia($business, (string) $contact->wa_id, $metaType, $url,
                $caption !== '' ? $caption : null, $metaType === 'document' ? ($displayName ?: null) : null);
            $message->forceFill(['wamid' => $result['wamid'] ?? null, 'status' => 'sent', 'sent_at' => now()])->save();
        } catch (\Throwable $e) {
            $message->forceFill(['status' => 'failed', 'error_code' => 'SEND_ERROR', 'error_message' => mb_substr($e->getMessage(), 0, 1000)])->save();
            Log::error('[bot] media send failed', ['conversation_id' => $conversation->id, 'error' => $e->getMessage()]);
        }

        $preview = $caption ?: '['.$metaType.']';
        Conversation::withoutGlobalScope('business')->whereKey($conversation->id)->update([
            'is_bot_active' => true, 'last_message_at' => now(), 'last_message_preview' => mb_substr($preview, 0, 255),
        ]);

        return $message;
    }

    /** Send a WhatsApp Flow (interactive `flow`) message. */
    public function sendFlow(Conversation $conversation, array $params): ?Message
    {
        $interactive = array_filter([
            'type' => 'flow',
            'header' => ! empty($params['header']) ? ['type' => 'text', 'text' => $params['header']] : null,
            'body' => ['text' => $params['body'] ?: ' '],
            'footer' => ! empty($params['footer']) ? ['text' => $params['footer']] : null,
            'action' => [
                'name' => 'flow',
                'parameters' => [
                    'flow_message_version' => '3',
                    'flow_token' => $params['flow_token'],
                    'flow_id' => $params['meta_flow_id'],
                    'flow_cta' => $params['button_text'] ?: 'Open',
                    'flow_action' => 'navigate',
                    'flow_action_payload' => ['screen' => $params['first_screen'] ?: 'SCREEN_A'],
                ],
            ],
        ]);

        return $this->sendInteractive($conversation, $interactive);
    }

    /**
     * Send products from the business catalog: one product → `product`, several → `product_list`.
     * `$kind` = set (ids[0] is a product-set id) | product (ids are product ids). Ids resolve to retailer ids via Graph.
     */
    public function sendCatalog(Conversation $conversation, string $kind, array $ids, ?string $bodyText = null, ?string $headerText = null): ?Message
    {
        $business = Business::find($conversation->business_id);
        if (! $business || ! $business->catalog_id || ! $ids) {
            return null;
        }

        $retailerIds = [];
        try {
            if ($kind === 'set') {
                $res = $this->whatsApp->graph($business, 'GET', '/'.$ids[0].'/products', ['fields' => 'retailer_id', 'limit' => 30]);
                $body = $res['response'] ?? $res; // graph() returns the decoded Graph body
                foreach ($body['data'] ?? [] as $p) {
                    if (! empty($p['retailer_id'])) {
                        $retailerIds[] = (string) $p['retailer_id'];
                    }
                }
            } else {
                foreach (array_slice($ids, 0, 30) as $productId) {
                    $res = $this->whatsApp->graph($business, 'GET', '/'.$productId, ['fields' => 'retailer_id']);
                    $body = $res['response'] ?? $res; // graph() returns the decoded Graph body
                    if (! empty($body['retailer_id'])) {
                        $retailerIds[] = (string) $body['retailer_id'];
                    }
                }
            }
        } catch (\Throwable $e) {
            Log::warning('[bot] catalog product lookup failed', ['error' => $e->getMessage()]);
        }

        return $this->sendRetailerProducts($conversation, $business, $retailerIds, $bodyText, $headerText);
    }

    /**
     * Products found by a Search product step: tappable cards when every one is in the connected WhatsApp
     * catalog, else a text list (also on the channels that have no cards).
     *
     * @param  Collection<int, Product>  $products
     */
    public function sendFoundProducts(Conversation $conversation, Collection $products, ?string $intro): ?Message
    {
        $business = Business::find($conversation->business_id);
        if ($business?->catalog_id && $conversation->isWhatsapp() && $products->every(fn (Product $p) => $p->meta_synced_at !== null)) {
            return $this->sendRetailerProducts($conversation, $business, $products->map->catalogRetailerId()->all(), $intro);
        }

        return $this->sendText($conversation, self::productList($products, $intro));
    }

    /** @param  Collection<int, Product>  $products */
    public static function productList(Collection $products, ?string $intro): string
    {
        $lines = $products->map(fn (Product $p) => '• '.$p->name
            .($p->price !== null ? ': '.number_format($p->effectivePrice(), 2).' '.$p->currency : '')
            .(ProductSearch::inStock($p) ? '' : ' (out of stock)'))->implode("\n");

        return trim(trim((string) $intro)."\n\n".$lines);
    }

    /** @param  string[]  $retailerIds */
    private function sendRetailerProducts(Conversation $conversation, Business $business, array $retailerIds, ?string $bodyText, ?string $headerText = null): ?Message
    {
        if (! $retailerIds) {
            return null;
        }

        $header = mb_substr($headerText ?: 'Products', 0, 60);
        $interactive = count($retailerIds) === 1
            ? array_filter([
                'type' => 'product',
                'body' => $bodyText ? ['text' => $bodyText] : null,
                'action' => ['catalog_id' => $business->catalog_id, 'product_retailer_id' => $retailerIds[0]],
            ])
            : [
                'type' => 'product_list',
                'header' => ['type' => 'text', 'text' => $header],
                'body' => ['text' => $bodyText ?: 'Browse our products'],
                'action' => [
                    'catalog_id' => $business->catalog_id,
                    'sections' => [[
                        'title' => mb_substr($header, 0, 24),
                        'product_items' => array_map(fn ($id) => ['product_retailer_id' => $id], array_slice($retailerIds, 0, 30)),
                    ]],
                ],
            ];

        return $this->sendInteractive($conversation, $interactive);
    }

    /** Activity line in the conversation timeline, e.g. `[bot:{"kind":"bot","event":"started",...}]`. */
    public function recordActivity(Conversation $conversation, array $data): void
    {
        try {
            $message = new Message([
                'conversation_id' => $conversation->id, 'direction' => 'outbound', 'type' => 'system',
                'text' => '[bot:'.json_encode(['kind' => 'bot'] + $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES).']',
                'sender_type' => 'system', 'status' => 'sent', 'payload' => ['kind' => 'bot'] + $data,
            ]);
            $message->business_id = $conversation->business_id;
            $message->save();
        } catch (\Throwable $e) {
            Log::warning('[bot] could not record activity', ['conversation_id' => $conversation->id, 'error' => $e->getMessage()]);
        }
    }

    private function touch(Conversation $conversation, bool $claimForBot): void
    {
        $updates = ['updated_at' => now()];
        if ($claimForBot) {
            $updates['is_bot_active'] = true;
        }
        Conversation::withoutGlobalScope('business')->whereKey($conversation->id)->update($updates);
    }
}
