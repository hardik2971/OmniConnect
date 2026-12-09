<?php

namespace App\Services\WhatsApp;

use App\Exceptions\WhatsAppException;
use App\Models\Business;
use App\Models\MessageTemplate;
use App\Models\TemplateCatalog;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Message templates: local rows mirrored to Meta (WABA /message_templates). Create submits to Meta when the
 * channel is connected (otherwise a DRAFT is kept), sync pulls Meta's list, import builds a template from the
 * seeded catalog (media headers get a sample handle through the resumable upload API).
 */
class TemplateService
{
    public const CATEGORIES = ['MARKETING', 'UTILITY', 'AUTHENTICATION'];

    public function __construct(private WhatsAppCloudService $cloud) {}

    public function format(MessageTemplate $t): array
    {
        return [
            'id' => $t->id,
            'name' => $t->name,
            'language' => $t->language,
            'category' => $t->category,
            'status' => $t->status,
            'components' => $t->components ?? [],
            'parameter_format' => $t->parameter_format,
            'rejected_reason' => $t->rejected_reason,
            'meta_template_id' => $t->meta_template_id,
            'quality_score' => $t->quality_score ?? null,
            'click_tracking_enabled' => (bool) $t->click_tracking_enabled,
            'synced_at' => $t->synced_at?->toIso8601String(),
            'created_by' => $t->created_by,
            'created_at' => $t->created_at?->toIso8601String(),
            'updated_at' => $t->updated_at?->toIso8601String(),
        ];
    }

    /** Structural checks mirroring Meta's limits, so obvious mistakes fail fast with a 422. */
    public function validateComponents(array $components, string $category): array
    {
        $out = [];
        $types = [];
        foreach (array_values($components) as $i => $c) {
            if (! is_array($c) || empty($c['type'])) {
                throw ValidationException::withMessages(["components.$i.type" => 'Each component needs a type.']);
            }
            $type = strtoupper((string) $c['type']);
            if (! in_array($type, ['HEADER', 'BODY', 'FOOTER', 'BUTTONS', 'CAROUSEL', 'LIMITED_TIME_OFFER'], true)) {
                throw ValidationException::withMessages(["components.$i.type" => "Unknown component type \"$type\"."]);
            }
            if (isset($types[$type])) {
                throw ValidationException::withMessages(["components.$i.type" => "Only one $type component is allowed."]);
            }
            $types[$type] = true;
            $c['type'] = $type;
            if ($type === 'BODY' && $category !== 'AUTHENTICATION') {
                $text = (string) ($c['text'] ?? '');
                if (trim($text) === '' || mb_strlen($text) > 1024) {
                    throw ValidationException::withMessages(["components.$i.text" => 'Body text is required (max 1024 characters).']);
                }
            }
            if ($type === 'HEADER') {
                $c['format'] = strtoupper((string) ($c['format'] ?? 'TEXT'));
                if ($c['format'] === 'TEXT' && mb_strlen((string) ($c['text'] ?? '')) > 60) {
                    throw ValidationException::withMessages(["components.$i.text" => 'Header text can be at most 60 characters.']);
                }
            }
            if ($type === 'FOOTER' && mb_strlen((string) ($c['text'] ?? '')) > 60) {
                throw ValidationException::withMessages(["components.$i.text" => 'Footer text can be at most 60 characters.']);
            }
            if ($type === 'BUTTONS') {
                $buttons = array_values((array) ($c['buttons'] ?? []));
                if (! $buttons || count($buttons) > 10) {
                    throw ValidationException::withMessages(["components.$i.buttons" => 'Add between 1 and 10 buttons.']);
                }
                foreach ($buttons as $j => $b) {
                    $buttons[$j]['type'] = strtoupper((string) ($b['type'] ?? 'QUICK_REPLY'));
                    if ($buttons[$j]['type'] !== 'OTP' && $buttons[$j]['type'] !== 'COPY_CODE' && mb_strlen((string) ($b['text'] ?? '')) > 25) {
                        throw ValidationException::withMessages(["components.$i.buttons.$j.text" => 'Button text can be at most 25 characters.']);
                    }
                }
                $c['buttons'] = $buttons;
            }
            $out[] = $c;
        }
        if (! isset($types['BODY'])) {
            throw ValidationException::withMessages(['components' => 'A BODY component is required.']);
        }

        return $out;
    }

    public function create(Business $b, array $data, ?User $actor): array
    {
        $category = strtoupper($data['category']);
        $components = $this->validateComponents($data['components'], $category);
        $name = $data['name'];
        $language = $data['language'] ?? 'en';
        if (MessageTemplate::where('name', $name)->where('language', $language)->exists()) {
            throw ValidationException::withMessages(['name' => 'A template with this name and language already exists.']);
        }
        $row = [
            'name' => $name,
            'language' => $language,
            'category' => $category,
            'components' => $components,
            'parameter_format' => $data['parameter_format'] ?? 'positional',
            'click_tracking_enabled' => (bool) ($data['click_tracking_enabled'] ?? false),
            'created_by' => $actor?->id,
            'status' => 'DRAFT',
        ];

        $submitted = false;
        if (($data['submit'] ?? true) && $b->waba_id && $b->access_token) {
            $components = $row['components'] = $this->withMediaSamples($b, $components);
            $res = $this->cloud->graph($b, 'POST', $b->waba_id.'/message_templates', array_filter([
                'name' => $name,
                'language' => $language,
                'category' => $category,
                'components' => $components,
                'parameter_format' => strtoupper($row['parameter_format']) === 'NAMED' ? 'NAMED' : null,
                'allow_category_change' => $data['allow_category_change'] ?? null,
            ], fn ($v) => $v !== null));
            $row['meta_template_id'] = $res['id'] ?? null;
            $row['status'] = strtoupper((string) ($res['status'] ?? 'PENDING'));
            $row['category'] = strtoupper((string) ($res['category'] ?? $category));
            $row['synced_at'] = now();
            $submitted = true;
        }

        return [MessageTemplate::create($row), $submitted];
    }

    public function update(Business $b, MessageTemplate $t, array $data): MessageTemplate
    {
        $updates = [];
        $category = strtoupper($data['category'] ?? $t->category);
        if (isset($data['components'])) {
            $updates['components'] = $this->validateComponents($data['components'], $category);
        }
        if (isset($data['category'])) {
            $updates['category'] = $category;
        }
        if (array_key_exists('click_tracking_enabled', $data)) {
            $updates['click_tracking_enabled'] = (bool) $data['click_tracking_enabled'];
        }
        $metaChange = array_intersect_key($updates, array_flip(['components', 'category']));
        if ($metaChange && $t->meta_template_id) {
            $this->cloud->graph($b, 'POST', $t->meta_template_id, $metaChange);
            $updates['status'] = 'PENDING';
            $updates['rejected_reason'] = null;
        } elseif (($data['submit'] ?? false) && ! $t->meta_template_id) {
            // A draft (never sent to Meta) is submitted on request, whether or not its content changed.
            if (! $b->waba_id || ! $b->access_token) {
                throw ValidationException::withMessages(['submit' => 'Connect a WhatsApp number in Settings › WhatsApp channel before submitting templates for review.']);
            }
            $components = $this->withMediaSamples($b, $updates['components'] ?? $t->components ?? []);
            $res = $this->cloud->graph($b, 'POST', $b->waba_id.'/message_templates', array_filter([
                'name' => $t->name, 'language' => $t->language, 'category' => $category, 'components' => $components,
                'parameter_format' => strtoupper((string) $t->parameter_format) === 'NAMED' ? 'NAMED' : null,
                'allow_category_change' => $data['allow_category_change'] ?? null,
            ], fn ($v) => $v !== null));
            $updates += [
                'components' => $components,
                'meta_template_id' => $res['id'] ?? null,
                'status' => strtoupper((string) ($res['status'] ?? 'PENDING')),
                'category' => strtoupper((string) ($res['category'] ?? $category)),
                'rejected_reason' => null,
                'synced_at' => now(),
            ];
        }
        $t->update($updates);

        return $t;
    }

    /** Meta reviews a media header only with a sample file: attach a generated one when none was given (best effort). */
    private function withMediaSamples(Business $b, array $components): array
    {
        foreach ($components as &$c) {
            if (strtoupper((string) ($c['type'] ?? '')) === 'HEADER' && in_array(strtoupper((string) ($c['format'] ?? '')), ['IMAGE', 'DOCUMENT', 'VIDEO'], true)
                && empty($c['example']['header_handle'])) {
                try {
                    $c['example'] = ['header_handle' => [$this->sampleHeaderHandle($b, strtoupper((string) $c['format']))]];
                } catch (\Throwable $e) {
                    Log::info('Template sample header upload skipped', ['error' => $e->getMessage()]);
                }
            }
        }
        unset($c);

        return $components;
    }

    public function delete(Business $b, MessageTemplate $t): void
    {
        if ($t->meta_template_id && $b->waba_id && $b->access_token) {
            try {
                $query = http_build_query(['name' => $t->name, 'hsm_id' => $t->meta_template_id]);
                $this->cloud->graph($b, 'DELETE', $b->waba_id.'/message_templates?'.$query);
            } catch (WhatsAppException $e) {
                // Already deleted on Meta (code 100 / subcode 2593002) is fine; anything else is surfaced.
                if (! in_array($e->metaCode, [100], true)) {
                    throw $e;
                }
            }
        }
        $t->delete();
    }

    /** Pulls every template from the WABA; local rows are matched by (name, language). */
    public function sync(Business $b): array
    {
        if (! $b->waba_id || ! $b->access_token) {
            throw WhatsAppException::notConnected();
        }
        $seen = [];
        $created = $updated = 0;
        $path = $b->waba_id.'/message_templates';
        $params = ['fields' => 'id,name,language,status,category,components,rejected_reason,parameter_format,quality_score', 'limit' => 100];
        $guard = 0;
        do {
            $res = $this->cloud->graph($b, 'GET', $path, $params);
            foreach ($res['data'] ?? [] as $row) {
                if (empty($row['name'])) {
                    continue;
                }
                $t = MessageTemplate::where('name', $row['name'])->where('language', $row['language'] ?? 'en')->first() ?? new MessageTemplate;
                $isNew = ! $t->exists;
                $t->fill([
                    'name' => $row['name'],
                    'language' => $row['language'] ?? 'en',
                    'meta_template_id' => $row['id'] ?? $t->meta_template_id,
                    'status' => strtoupper((string) ($row['status'] ?? 'PENDING')),
                    'category' => strtoupper((string) ($row['category'] ?? $t->category ?? 'UTILITY')),
                    'components' => $row['components'] ?? $t->components ?? [],
                    'parameter_format' => strtolower((string) ($row['parameter_format'] ?? 'positional')),
                    'rejected_reason' => ($row['rejected_reason'] ?? 'NONE') !== 'NONE' ? mb_substr((string) $row['rejected_reason'], 0, 255) : null,
                    'synced_at' => now(),
                ]);
                $t->save();
                $seen[] = $t->id;
                $isNew ? $created++ : $updated++;
            }
            $next = $res['paging']['next'] ?? null;
            if ($next) {
                $path = $next;
                $params = [];
            }
        } while ($next && ++$guard < 50);

        // Templates deleted on Meta disappear locally (drafts never submitted are kept).
        $removed = MessageTemplate::whereNotNull('meta_template_id')->whereNotIn('id', $seen ?: ['-'])->delete();

        return ['synced' => count($seen), 'created' => $created, 'updated' => $updated, 'removed' => $removed];
    }

    /** Creates (and submits) a business template from a catalog entry. */
    public function importFromCatalog(Business $b, TemplateCatalog $entry, ?string $name, ?string $language, ?User $actor): array
    {
        $name = $name ?: $entry->slug;
        $name = strtolower(preg_replace('/[^a-z0-9_]+/i', '_', $name));
        $language = $language ?: strtolower((string) $entry->language) ?: 'en';
        $components = $this->catalogComponents($entry);

        if ($b->waba_id && $b->access_token) {
            foreach ($components as &$c) {
                if ($c['type'] === 'HEADER' && in_array($c['format'], ['IMAGE', 'DOCUMENT', 'VIDEO'], true)) {
                    $c['example'] = ['header_handle' => [$this->sampleHeaderHandle($b, $c['format'])]];
                }
            }
            unset($c);
        }

        return $this->create($b, [
            'name' => $name, 'language' => $language, 'category' => $entry->category, 'components' => $components, 'allow_category_change' => true,
        ], $actor);
    }

    /** Converts a catalog entry (body with {{n}}, samples, simplified buttons) to Meta components. */
    public function catalogComponents(TemplateCatalog $entry): array
    {
        $components = [];
        $header = $entry->header;
        if (is_array($header) && ! empty($header['type'])) {
            $format = strtoupper($header['type']);
            $components[] = $format === 'TEXT'
                ? ['type' => 'HEADER', 'format' => 'TEXT', 'text' => (string) ($header['text'] ?? $entry->name)]
                : ['type' => 'HEADER', 'format' => $format];
        }
        $samples = (array) ($entry->samples ?? []);
        $body = ['type' => 'BODY', 'text' => $entry->body];
        preg_match_all('/\{\{\s*(\d+)\s*\}\}/', $entry->body, $m);
        $indexes = array_values(array_unique($m[1] ?? []));
        if ($indexes) {
            sort($indexes, SORT_NUMERIC);
            $body['example'] = ['body_text' => [array_map(fn ($i) => (string) ($samples[$i] ?? 'Sample '.$i), $indexes)]];
        }
        $components[] = $body;
        if ($entry->footer) {
            $components[] = ['type' => 'FOOTER', 'text' => mb_substr($entry->footer, 0, 60)];
        }
        $buttons = [];
        foreach ((array) ($entry->buttons ?? []) as $btn) {
            $label = mb_substr((string) ($btn['label'] ?? $btn['text'] ?? 'Open'), 0, 25);
            $buttons[] = match ($btn['type'] ?? 'quick_reply') {
                'visit_website', 'url' => ['type' => 'URL', 'text' => $label, 'url' => ($btn['url'] ?? '') ?: rtrim((string) config('services.website_url', 'https://example.com'), '/')],
                'copy_offer_code', 'copy_code' => ['type' => 'COPY_CODE', 'example' => (string) ($btn['code'] ?? 'OFFER10')],
                'call', 'phone_number' => ['type' => 'PHONE_NUMBER', 'text' => $label, 'phone_number' => (string) ($btn['phone_number'] ?? '+10000000000')],
                default => ['type' => 'QUICK_REPLY', 'text' => $label],
            };
        }
        if ($buttons) {
            $components[] = ['type' => 'BUTTONS', 'buttons' => $buttons];
        }

        return $components;
    }

    /**
     * Uploads a generated sample (PNG for images/videos fallback, a 1-page PDF for documents) through the Graph
     * resumable upload API and returns the header handle Meta needs for media-header template review.
     */
    public function sampleHeaderHandle(Business $b, string $format): string
    {
        [$bytes, $mime] = $format === 'DOCUMENT' ? [$this->samplePdf(), 'application/pdf'] : [$this->samplePng(), 'image/png'];

        return $this->resumableUpload($b, $bytes, $mime);
    }

    public function resumableUpload(Business $b, string $bytes, string $mime): string
    {
        $appId = (string) config('services.meta.app_id');
        if ($appId === '') {
            throw new \App\Exceptions\ServiceUnavailableException('Media uploads to Meta need META_APP_ID to be configured.');
        }
        $token = $this->cloud->token($b);
        $session = $this->cloud->graph($b, 'POST', $appId.'/uploads?'.http_build_query(['file_length' => strlen($bytes), 'file_type' => $mime]));
        if (empty($session['id'])) {
            throw new WhatsAppException('Meta did not start the upload session.', null, 502);
        }
        $response = Http::withHeaders(['Authorization' => 'OAuth '.$token, 'file_offset' => '0'])
            ->withBody($bytes, $mime)->timeout(120)
            ->post($this->cloud->baseUrl().'/'.$session['id']);
        $data = $response->json() ?? [];
        if ($response->failed() || empty($data['h'])) {
            throw WhatsAppException::fromResponse($data, $response->status(), 'Meta rejected the media upload.');
        }

        return (string) $data['h'];
    }

    private function samplePng(): string
    {
        if (function_exists('imagecreatetruecolor')) {
            $img = imagecreatetruecolor(800, 418);
            imagefill($img, 0, 0, imagecolorallocate($img, 37, 211, 102));
            ob_start();
            imagepng($img);
            $png = (string) ob_get_clean();
            imagedestroy($img);

            return $png;
        }

        // 1×1 green PNG fallback (no GD available).
        return base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADElEQVR4nGNQ1jcCAAEsAJXFjGyPAAAAAElFTkSuQmCC');
    }

    private function samplePdf(): string
    {
        $objects = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>',
            null,
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
        ];
        $stream = 'BT /F1 24 Tf 72 760 Td (Sample document) Tj ET';
        $objects[3] = '<< /Length '.strlen($stream)." >>\nstream\n".$stream."\nendstream";
        $pdf = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objects as $i => $obj) {
            $offsets[] = strlen($pdf);
            $pdf .= ($i + 1)." 0 obj\n".$obj."\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= "xref\n0 ".(count($objects) + 1)."\n0000000000 65535 f \n";
        foreach ($offsets as $o) {
            $pdf .= sprintf("%010d 00000 n \n", $o);
        }

        return $pdf.'trailer << /Size '.(count($objects) + 1)." /Root 1 0 R >>\nstartxref\n".$xref."\n%%EOF";
    }
}
