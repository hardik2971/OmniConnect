# OmniConnect — production deploy

| Part | Where | URL |
|---|---|---|
| Website (Next.js) | Firebase Hosting, site `omniconnect-infidec` + SSR function (asia-south1) | https://omniconnect-infidec.web.app |
| Platform (Next.js) | Firebase Hosting, site `omniconnect-infidec-platform` + SSR function (asia-south1) | https://omniconnect-infidec-platform.web.app |
| API (Laravel 12) + Reverb + queue + scheduler | Ubuntu server 46.202.167.173 (nginx, PHP 8.3-FPM, MySQL) | https://omniconnect-api.46-202-167-173.sslip.io |

The API host is an sslip.io name (it resolves to the server IP) with a Let's Encrypt certificate.
To use your own domain, point an A record at 46.202.167.173, set `OMNI_API_HOST=api.example.com`, and re-run the setup, the release and the web env steps.

## Prerequisites
- `secret/.env` (SSH_*, DB_*) and `secret/omniconnect-infidec-firebase.json` are present.
- `omniconnect-api/.env` is the source of the app settings. The deploy rewrites it for production in memory and keeps the same `APP_KEY`, because the database is shared.
- firebase-tools is logged in as the project owner (`firebase login:list`). The web frameworks experiment is on (`firebase experiments:enable webframeworks`).

## API (server)
```bash
node deploy/deploy-api.mjs --setup    # once: nginx site, TLS cert, systemd units (queue, reverb), cron
node deploy/deploy-api.mjs            # each release: upload, composer, migrate, optimize, switch, restart
node deploy/deploy-api.mjs --status   # services + /api/v1/health
```
The server layout is `/var/www/omniconnect-api/{releases,shared,current}`. The script keeps the newest 3 releases.
It checks each nginx change with `nginx -t` and removes the change again if the test fails, so the other sites on the box are never affected.

## Web apps (Firebase)
```bash
node deploy/make-web-env.mjs          # writes .env.production for both apps (git-ignored)
firebase deploy --only hosting        # builds both apps, deploys SSR functions + static assets
firebase deploy --only hosting:omniconnect-infidec-platform   # one site only
```
`firebase.json` maps each site to its app folder. firebase-tools warns that Next 16.5 is newer than its tested range (12–16.0). The build and packaging have been verified with `--dry-run`.

## After the first deploy, in external consoles
- Google OAuth client: add the authorised JavaScript origins `https://omniconnect-infidec-platform.web.app` and `https://omniconnect-infidec.web.app`. Add the redirect URIs under `https://omniconnect-api.46-202-167-173.sslip.io/...` if you use Sheets.
- Meta app: set the WhatsApp webhook to `https://omniconnect-api.46-202-167-173.sslip.io/api/v1/webhooks/whatsapp` with your verify token. Add the platform domain to the app domains and the embedded signup settings.
- Razorpay, Shopify and HubSpot webhooks and redirects: use the same API host.
