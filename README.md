# OmniConnect

Multi-tenant WhatsApp Business automation platform: team inbox, campaigns, drips & sequences,
no-code chatbots, automation rules, AI assistant, commerce & payments, connectors, analytics and billing.

| Folder | What | Stack | Dev URL |
|---|---|---|---|
| [omniconnect-api](omniconnect-api) | REST API, webhooks, queues, websockets | Laravel 12 · PHP 8.2+ · MySQL 8 · Sanctum · Reverb | http://localhost:8000/api/v1 |
| [omniconnect-front](omniconnect-front) | Customer platform (dashboard) | Next.js 16 · React 19 · Tailwind v4 · framer-motion | http://localhost:3001 |
| [omniconnect-website](omniconnect-website) | Marketing website | Next.js 16 · React 19 · Tailwind v4 · framer-motion | http://localhost:3000 |
| [docs/API_CONTRACT.md](docs/API_CONTRACT.md) | Shared API contract (paths, envelope, auth, realtime) | — | — |
| `secret/` | Real credentials (`secret/.env`). **Git-ignored. Never commit.** | — | — |

## Local setup

```bash
# 1. Database tunnel (dev PC → Ubuntu MySQL). Reads secret/.env.
cd omniconnect-api && npm install && npm run db:tunnel      # keep running

# 2. API
cd omniconnect-api
composer install
cp .env.example .env   # then fill DB_PASSWORD etc. from secret/.env, and run: php artisan key:generate
php artisan migrate --seed
php artisan serve --port=8000      # API
php artisan queue:work             # jobs (campaigns, webhooks, reports)
php artisan schedule:work          # schedulers
php artisan reverb:start           # websockets

# 3. Platform
cd omniconnect-front && npm install && cp .env.example .env.local && npm run dev   # :3001

# 4. Website
cd omniconnect-website && npm install && cp .env.example .env.local && npm run dev # :3000
```

## Production (Ubuntu)

- PHP 8.3+ recommended (enables upgrading to Laravel 13), Nginx → `php-fpm` for the API, MySQL 8 local on the server (`DB_HOST=127.0.0.1`, `DB_PORT=3306` — no tunnel needed on the server).
- Supervisor programs: `php artisan queue:work`, `php artisan reverb:start`; cron: `* * * * * php artisan schedule:run`.
- Next.js apps: `npm run build && npm run start` under PM2 or systemd, behind Nginx.
