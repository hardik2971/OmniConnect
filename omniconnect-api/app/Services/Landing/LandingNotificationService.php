<?php

namespace App\Services\Landing;

use App\Models\LandingPageNotification;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Log;

/**
 * Devices and web push for the marketing website (port of landing-page-notification.service +
 * landing-retention-scheduler). One row per browser: saved on cookie Accept, given push
 * credentials once notifications are allowed, welcomed, and reachable by the team's broadcast.
 */
class LandingNotificationService
{
    public const PUSH_HOSTS = [
        'fcm.googleapis.com',
        '/\.push\.services\.mozilla\.com$/',
        '/\.notify\.windows\.com$/',
        'web.push.apple.com',
    ];

    public const BATCH_SIZE = 50;

    /** Above this many recipients /send queues the broadcast. */
    public const BACKGROUND_SEND_THRESHOLD = 500;

    public const RETENTION_MONTHS = 13;

    public const WELCOME = [
        'en' => ['title' => 'Notifications are on', 'body' => "We'll let you know about new offers and launches.", 'url' => '/'],
        'pt' => ['title' => 'Notificações ativadas', 'body' => 'Avisaremos você sobre novas ofertas e lançamentos.', 'url' => '/pt'],
    ];

    public function __construct(private readonly WebPushSender $push) {}

    public static function hashEndpoint(string $endpoint): string
    {
        return hash('sha256', $endpoint);
    }

    public static function endpointHost(?string $endpoint): string
    {
        if (! $endpoint) {
            return 'none';
        }

        return parse_url($endpoint, PHP_URL_HOST) ?: 'invalid';
    }

    public static function isAllowedEndpoint(string $endpoint): bool
    {
        $parts = parse_url($endpoint);
        if (($parts['scheme'] ?? null) !== 'https' || empty($parts['host'])) {
            return false;
        }
        $host = strtolower($parts['host']);
        foreach (self::PUSH_HOSTS as $allowed) {
            if (str_starts_with($allowed, '/') ? preg_match($allowed, $host) : $host === $allowed) {
                return true;
            }
        }

        return false;
    }

    /**
     * Create or refresh one browser's row. Returns [row, pushActivated] — pushActivated is true when
     * this call turned push on (first subscribe or re-subscribe), which earns the welcome push.
     */
    public function saveDevice(?string $visitorId, string $locale, ?string $page, ?array $push): array
    {
        try {
            return $this->saveOnce($visitorId, $locale, $page, $push);
        } catch (UniqueConstraintViolationException) {
            return $this->saveOnce($visitorId, $locale, $page, $push);
        }
    }

    private function saveOnce(?string $visitorId, string $locale, ?string $page, ?array $push): array
    {
        $hash = $push ? self::hashEndpoint($push['endpoint']) : null;
        $byVisitor = $visitorId ? LandingPageNotification::query()->where('visitor_id', $visitorId)->first() : null;
        $byEndpoint = $hash ? LandingPageNotification::query()->where('endpoint_hash', $hash)->first() : null;
        if ($byVisitor && $byEndpoint && $byVisitor->id !== $byEndpoint->id) {
            $byEndpoint->delete();
        }
        $existing = $byVisitor ?? $byEndpoint;

        $values = ['visitor_id' => $visitorId, 'locale' => $locale, 'last_seen_at' => now()];
        if ($push) {
            $values += ['endpoint' => $push['endpoint'], 'endpoint_hash' => $hash, 'p256dh' => $push['p256dh'], 'auth' => $push['auth'], 'is_active' => true];
        }
        $pushWasActive = (bool) ($existing?->is_active && $existing->endpoint_hash);
        $pushActivated = $push !== null && ! $pushWasActive;

        if ($existing) {
            $existing->update($values + ['subscribed_page' => $existing->subscribed_page ?? $page]);

            return [$existing, $pushActivated];
        }

        $row = LandingPageNotification::query()->create($values + ['subscribed_page' => $page, 'is_active' => $push !== null]);

        return [$row, $pushActivated];
    }

    public function deactivate(string $endpoint): bool
    {
        return LandingPageNotification::query()->where('endpoint_hash', self::hashEndpoint($endpoint))->update(['is_active' => false]) > 0;
    }

    /** Cookie Reject: a visitor-only row is deleted; a row with push keeps it but loses the id. */
    public function forgetVisitor(string $visitorId): void
    {
        $row = LandingPageNotification::query()->where('visitor_id', $visitorId)->first();
        if (! $row) {
            return;
        }
        $row->endpoint_hash ? $row->update(['visitor_id' => null]) : $row->delete();
    }

    private static function payload(string $title, string $body, string $url): array
    {
        return ['title' => $title, 'body' => $body, 'type' => 'landing', 'url' => $url, 'icon' => '/app-icon.png'];
    }

    /** @return 'sent'|'deactivated'|'failed' */
    public function deliver(LandingPageNotification $row, array $payload): string
    {
        if (! $row->endpoint || ! $row->p256dh || ! $row->auth) {
            return 'failed';
        }
        try {
            $result = $this->push->send($row->endpoint, $row->p256dh, $row->auth, $payload);
            if ($result['expired']) {
                $row->update(['is_active' => false]);

                return 'deactivated';
            }
            if (! $result['ok']) {
                return 'failed';
            }
            $row->update(['last_sent_at' => now()]);

            return 'sent';
        } catch (\Throwable $e) {
            Log::warning('[landing-push] send failed', ['row' => $row->id, 'host' => self::endpointHost($row->endpoint), 'error' => $e->getMessage()]);

            return 'failed';
        }
    }

    public function sendWelcome(LandingPageNotification $row): void
    {
        if (! $this->push->isConfigured()) {
            return;
        }
        $w = self::WELCOME[$row->locale === 'pt' ? 'pt' : 'en'];
        $this->deliver($row, self::payload($w['title'], $w['body'], $w['url']));
    }

    private function recipients(?string $locale)
    {
        return LandingPageNotification::query()->where('is_active', true)->whereNotNull('endpoint_hash')
            ->when($locale, fn ($q) => $q->where('locale', $locale));
    }

    public function countRecipients(?string $locale): int
    {
        return $this->recipients($locale)->count();
    }

    /** @return array{total:int,sent:int,deactivated:int,failed:int} */
    public function broadcast(array $params): array
    {
        $locale = $params['locale'] ?? null;
        $payload = self::payload($params['title'], $params['body'], $params['url'] ?? ($locale === 'pt' ? '/pt' : '/'));
        $counts = ['total' => 0, 'sent' => 0, 'deactivated' => 0, 'failed' => 0];
        $this->recipients($locale)->orderBy('id')->chunkById(self::BATCH_SIZE, function ($rows) use (&$counts, $payload) {
            foreach ($rows as $row) {
                $counts['total']++;
                $counts[$this->deliver($row, $payload)]++;
            }
        });

        return $counts;
    }

    /** Retention: delete push-less rows not seen for RETENTION_MONTHS. */
    public function pruneStale(int $batchLimit = 1000, int $maxBatches = 20): int
    {
        $cutoff = now()->subMonths(self::RETENTION_MONTHS);
        $deleted = 0;
        for ($i = 0; $i < $maxBatches; $i++) {
            $ids = LandingPageNotification::query()->where('is_active', false)->where('last_seen_at', '<', $cutoff)
                ->limit($batchLimit)->pluck('id');
            if ($ids->isEmpty()) {
                break;
            }
            $deleted += LandingPageNotification::query()->whereIn('id', $ids)->delete();
            if ($ids->count() < $batchLimit) {
                break;
            }
        }

        return $deleted;
    }
}
