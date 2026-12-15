<?php

namespace App\Services\Connectors;

use App\Models\Business;
use App\Models\ConnectorApiLog;
use App\Models\ConnectorApiToken;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Connector API token lifecycle. Token shape: wa_live_<43 url-safe chars>.
 * Only sha256(raw) (lookup key) and wa_live_ + first 8 chars (display hint) are stored;
 * the raw token is returned once, from create().
 */
class ConnectorTokenService
{
    public const PREFIX = 'wa_live_';

    public static function hash(string $rawToken): string
    {
        return hash('sha256', $rawToken);
    }

    /** @return array{raw: string, hash: string, prefix: string} */
    public static function generate(): array
    {
        $secret = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $raw = self::PREFIX.$secret;

        return ['raw' => $raw, 'hash' => self::hash($raw), 'prefix' => self::PREFIX.substr($secret, 0, 8)];
    }

    /** Public-facing token shape (never includes token_hash). */
    public function format(ConnectorApiToken $token): array
    {
        return [
            'id' => $token->id,
            'name' => $token->name,
            'token_prefix' => $token->token_prefix,
            'scopes' => is_array($token->scopes) ? $token->scopes : [],
            'allowed_ips' => $token->allowed_ips ?? [],
            'is_active' => $token->is_active !== false,
            'status' => $token->status(),
            'expires_at' => $token->expires_at,
            'revoked_at' => $token->revoked_at,
            'last_used_at' => $token->last_used_at,
            'created_at' => $token->created_at,
            'updated_at' => $token->updated_at,
        ];
    }

    public const STATUSES = ['active', 'expired', 'revoked', 'all'];

    /**
     * One page of the current tenant's tokens, newest first, each with usage_count (its audit-log rows).
     * Filters: status = active (default: not revoked, not expired) | expired | revoked | all; search on name/prefix.
     */
    public function paginate(array $query): LengthAwarePaginator
    {
        $status = in_array($query['status'] ?? null, self::STATUSES, true) ? $query['status'] : 'active';
        $perPage = max(1, min(100, (int) ($query['per_page'] ?? 20)));
        $q = $this->scoped(ConnectorApiToken::query(), $status)->orderByDesc('created_at')->orderByDesc('id');
        if (($search = trim((string) ($query['search'] ?? ''))) !== '') {
            $like = '%'.Str::lower($search).'%';
            $q->where(fn ($w) => $w->whereRaw('LOWER(name) LIKE ?', [$like])->orWhereRaw('LOWER(token_prefix) LIKE ?', [$like]));
        }
        $page = $q->paginate($perPage, ['*'], 'page', max(1, (int) ($query['page'] ?? 1)));
        $counts = ConnectorApiLog::query()
            ->whereIn('connector_api_token_id', collect($page->items())->pluck('id')->all())
            ->select('connector_api_token_id', DB::raw('COUNT(*) as aggregate'))
            ->groupBy('connector_api_token_id')
            ->pluck('aggregate', 'connector_api_token_id');
        $page->setCollection($page->getCollection()->map(fn (ConnectorApiToken $t) => $this->format($t) + [
            'usage_count' => (int) ($counts[$t->id] ?? 0),
        ]));

        return $page;
    }

    /** Token totals per status for the filter tabs and the "Active tokens" card. */
    public function statusCounts(): array
    {
        return collect(self::STATUSES)->mapWithKeys(fn ($s) => [$s => $this->scoped(ConnectorApiToken::query(), $s)->count()])->all();
    }

    private function scoped(Builder $q, string $status): Builder
    {
        return match ($status) {
            'revoked' => $q->whereNotNull('revoked_at'),
            'expired' => $q->whereNull('revoked_at')->whereNotNull('expires_at')->where('expires_at', '<=', now()),
            'active' => $q->whereNull('revoked_at')->where(fn ($w) => $w->whereNull('expires_at')->orWhere('expires_at', '>', now())),
            default => $q,
        };
    }

    /** Creates a token in the current tenant. Returns the metadata PLUS the raw token (only time it is visible). */
    public function create(string $name, array $scopes, ?string $expiresAt, ?string $userId, array $allowedIps = []): array
    {
        $name = trim($name);
        $scopes = array_values(array_unique(array_map('strval', $scopes)));
        $invalid = array_values(array_filter($scopes, fn ($s) => ! ConnectorScopes::isValid($s)));
        if ($invalid) {
            throw ValidationException::withMessages(['scopes' => ['Invalid scope(s): '.implode(', ', $invalid)]]);
        }

        // Names are unique (case-insensitively) among live tokens so the logs' token column is unambiguous.
        $duplicate = ConnectorApiToken::query()
            ->whereNull('revoked_at')
            ->whereRaw('LOWER(name) = ?', [Str::lower($name)])
            ->exists();
        if ($duplicate) {
            throw ValidationException::withMessages(['name' => ['A token with this name already exists. Please choose a different name.']]);
        }

        $generated = self::generate();
        $token = ConnectorApiToken::create([
            'created_by' => $userId,
            'name' => $name,
            'token_prefix' => $generated['prefix'],
            'token_hash' => $generated['hash'],
            'scopes' => $scopes,
            'allowed_ips' => self::normalizeIps($allowedIps),
            'expires_at' => $expiresAt,
        ]);

        return ['token' => $generated['raw']] + $this->format($token->fresh());
    }

    /**
     * Changes a live token: is_active (false = paused) and/or allowed_ips ([] = any address).
     * Null when the tenant has no such live token.
     */
    public function update(string $id, array $data): ?array
    {
        $token = ConnectorApiToken::query()->whereNull('revoked_at')->find($id);
        if (! $token) {
            return null;
        }
        if (array_key_exists('allowed_ips', $data)) {
            $token->allowed_ips = self::normalizeIps($data['allowed_ips'] ?? []);
        }
        if (array_key_exists('is_active', $data)) {
            $token->is_active = $data['is_active'];
        }
        $token->save();

        return $this->format($token);
    }

    /** One IPv4/IPv6 address, or a CIDR range such as 203.0.113.0/24. */
    public static function isValidIpRange(string $value): bool
    {
        [$ip, $prefix] = array_pad(explode('/', trim($value), 2), 2, null);
        if (! filter_var($ip, FILTER_VALIDATE_IP)) {
            return false;
        }

        return $prefix === null || (ctype_digit($prefix) && (int) $prefix <= (str_contains($ip, ':') ? 128 : 32));
    }

    private static function normalizeIps(array $ips): ?array
    {
        return array_values(array_unique(array_map('trim', $ips))) ?: null;
    }

    /** Idempotent soft revoke. False when the token does not belong to the tenant. */
    public function revoke(string $id): bool
    {
        $token = ConnectorApiToken::query()->find($id);
        if (! $token) {
            return false;
        }
        if (! $token->revoked_at) {
            $token->forceFill(['revoked_at' => now()])->save();
        }

        return true;
    }

    /**
     * Authenticates a raw bearer token used from $ip (system context, no tenant yet). A token
     * refused for its address is returned as well, so the attempt can be logged.
     *
     * @return array{ok: bool, reason?: string, token?: ConnectorApiToken, business?: Business}
     */
    public function authenticate(string $rawToken, ?string $ip): array
    {
        if ($rawToken === '') {
            return ['ok' => false, 'reason' => 'invalid'];
        }

        $token = ConnectorApiToken::withoutGlobalScope('business')->where('token_hash', self::hash($rawToken))->first();
        if (! $token) {
            return ['ok' => false, 'reason' => 'invalid'];
        }
        if ($token->revoked_at) {
            return ['ok' => false, 'reason' => 'revoked'];
        }
        if ($token->expires_at && $token->expires_at->lte(now())) {
            return ['ok' => false, 'reason' => 'expired'];
        }

        if ($token->is_active === false) {
            return ['ok' => false, 'reason' => 'paused'];
        }

        // A deleted / deactivated business invalidates its tokens.
        $business = Business::find($token->business_id);
        if (! $business || ! $business->is_active) {
            return ['ok' => false, 'reason' => 'revoked'];
        }

        if ($token->allowed_ips && ! IpUtils::checkIp((string) $ip, $token->allowed_ips)) {
            return ['ok' => false, 'reason' => 'ip_not_allowed', 'token' => $token];
        }

        // Best-effort last-used stamp (never blocks auth).
        try {
            ConnectorApiToken::withoutGlobalScope('business')->whereKey($token->id)->update(['last_used_at' => now()]);
        } catch (\Throwable) {
        }

        return ['ok' => true, 'token' => $token, 'business' => $business];
    }
}
