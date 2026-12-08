# OmniConnect API — project guide

Laravel 12 (PHP 8.2+) REST API for OmniConnect, a multi-tenant WhatsApp Business automation SaaS.
Contract shared with the Next.js platform: `../docs/API_CONTRACT.md` (source of truth for paths, envelope, auth).
Reference implementation being re-platformed (Node/Express): `F:/DI_Local_Project/whatsapp-automation/WhatsApp_Automation_API`.

## Commands
```bash
php artisan serve --port=8000        # API
php artisan queue:work               # jobs (campaigns, webhooks, reports) — QUEUE_CONNECTION=database
php artisan schedule:work            # schedulers (routes/console.php)
php artisan reverb:start             # websockets (BROADCAST_CONNECTION=reverb)
npm run db:tunnel                    # SSH tunnel to the remote MySQL (reads ../secret/.env)
php artisan migrate                  # schema (real migration files — never rely on auto-sync)
```

## Architecture (mirror it)
- **Routes**: one file per feature in `routes/api/<feature>.php`, auto-loaded by `routes/api.php`; prefix `/api/v1`.
  Tenant routes: `Route::middleware(['auth:sanctum', 'business', 'business.required'])`. Gate writes with `role:<roles>`.
  Literal paths before `{id}`; constrain ids with `->whereUuid('id')`.
- **Controllers**: `app/Http/Controllers/Api/V1/*Controller.php`. Thin: validate → call service → `ApiResponse`.
  Plain CRUD resources extend `CrudController` (index/names/show/store/update/destroy with search, filters, sort, pagination).
  See `TagController` for the canonical example.
- **Services**: `app/Services/**` hold business logic and every external call (Meta Graph API, payments, AI…).
- **Models**: `app/Models`. Tenant tables extend `TenantModel` (UUID PK + `BelongsToBusiness` global scope that
  filters by `Tenant::id()` and stamps `business_id` on create). Non-tenant tables extend `BaseModel`.
  Cast JSON columns to `array`, secrets to `encrypted`. Put `$hidden` on secrets.
- **Jobs/Events**: `app/Jobs` (queued; call `Tenant::run($businessId, fn…)` inside `handle`), `app/Events` broadcast on
  `PrivateChannel('business.{id}')` with `broadcastAs()` names from the contract.
- **Enums**: `app/Enums` (string-backed). **Config** for integrations: `config/services.php`, read via `config()`, never `env()` outside config.

## Rules
- Every response uses `App\Support\ApiResponse` (`success`, `created`, `paginated`, `error`). Never hand-roll JSON.
- Validation via `$request->validate()` / FormRequests; errors are rendered as 422 envelopes automatically.
- Every query on tenant data goes through tenant models (global scope). System code with no tenant context
  (webhooks, schedulers) must resolve the business first and wrap work in `Tenant::run()`.
- UUID primary keys, snake_case columns/JSON, `business_id` FK with cascade delete on every tenant table.
- Migrations: real files, one per table group, named `2026_01_<dd>_<hhmmss>_create_<table>_table.php`. Never edit a
  migration that may have run in production; add a new one.
- No secrets in code. Keys belong in `.env`; `.env.example` lists every key with an empty value.
- External calls (Meta, Razorpay, Creem, Shopify, HubSpot, Google, Anthropic) use the `Http` facade with timeouts,
  and fail with a clear 4xx/5xx envelope when the integration isn't configured — never fatal.
