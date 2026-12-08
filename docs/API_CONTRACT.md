# OmniConnect — Shared API Contract (v1)

OmniConnect is a multi-tenant WhatsApp Business automation SaaS (team inbox, campaigns,
chatbots, automations, commerce, connectors, analytics, billing). It is a re-platform of
the reference product in `F:/DI_Local_Project/whatsapp-automation/` (Node/Express API +
Next.js front + Next.js website) onto:

| Repo | Path | Stack | Dev port |
|---|---|---|---|
| API | `F:/DI_Local_Project/OmniConnect/omniconnect-api` | Laravel 12 (PHP 8.2+), MySQL 8, Sanctum, Reverb (websockets), queues on `database` driver | 8000 |
| Platform | `F:/DI_Local_Project/OmniConnect/omniconnect-front` | Next.js 16 App Router, React 19, TS, Tailwind v4, framer-motion, TanStack Query, zustand | 3001 |
| Website | `F:/DI_Local_Project/OmniConnect/omniconnect-website` | Next.js 16 App Router, React 19, TS, Tailwind v4, framer-motion | 3000 |

Secrets live only in `F:/DI_Local_Project/OmniConnect/secret/.env` (never commit, never copy values into code or docs).
DB: MySQL database `omniConnect`, reached on the dev PC through an SSH tunnel at `127.0.0.1:33663`.

## Conventions (all repos must follow)

- **Base URL**: `{API_URL}/api/v1`. Frontend env: `NEXT_PUBLIC_API_URL=http://localhost:8000/api/v1`.
- **Auth**: Laravel Sanctum personal access tokens. Header `Authorization: Bearer <token>`.
  Login/register return `{ token, user, business }`.
- **Envelope** for every JSON response:
  `{ "success": true|false, "message": "string", "data": <any> }`.
  Paginated lists: `{ success, message, data: [...], pagination: { page, per_page, total, total_pages } }`.
  Validation errors (422): `{ success:false, message, errors: { field: [msg] } }`.
- **List query params**: `page` (1-based), `per_page` (default 20, max 100), `search`, `sort`, `order` (asc|desc), plus feature filters.
- **IDs**: UUID (char 36) primary keys on every table. **snake_case** for columns and JSON keys. Timestamps ISO-8601 `created_at`/`updated_at`.
- **Tenancy**: every business table has `business_id` (FK → `businesses.id`). The authenticated user's `business_id` scopes every query (global scope). A user may belong to several businesses through `business_user` (pivot with `roles` JSON); the active one is chosen at login (`POST /auth/select-account`).
- **Roles** (array per membership): `owner`, `administrator`, `broadcast_manager`, `template_manager`, `contact_manager`, `operator`, `developer`, `dashboard_viewer`, `billing_manager`, `automation_manager`. `owner`/`administrator` pass every role gate.
- **Realtime**: Laravel Reverb (Pusher protocol). Private channel `business.{businessId}`; events `conversation.updated`, `message.created`, `message.status`, `notification.created`, `call.updated`, `typing`. Front uses `laravel-echo` + `pusher-js`.
- **Public connector API** (`/api/v1/public/*`): separate bearer tokens from `connector_api_tokens` (hashed, with `scopes` JSON), not Sanctum.
- **Webhooks**: `GET|POST /api/v1/webhooks/whatsapp` (Meta verify token + `X-Hub-Signature-256` HMAC check).

## Endpoints

Every group below is mounted under `/api/v1/<prefix>`. Paths are relative to the prefix.
Unless noted (auth, otp, webhooks, public, redirect, landing-notifications, plans), all require auth.

### account-report-schedules
GET /  ·  POST /  ·  PATCH /:id  ·  DELETE /:id
### ai
POST /generate-image  ·  POST /campaign-copy  ·  POST /compliance-check  ·  POST /generate-flow  ·  GET /agent/knowledge  ·  PUT /agent/knowledge  ·  DELETE /agent/knowledge  ·  POST /agent/ask  ·  POST /agent/trigger-conversation  ·  POST /agent/suggest-reply
### attribute-keys
GET /names  ·  GET /  ·  PATCH /:id  ·  POST /  ·  POST /bulk  ·  DELETE /:id
### auth
POST /register  ·  POST /login  ·  POST /verify-2fa  ·  POST /resend-2fa-email  ·  POST /apple  ·  POST /apple/callback  ·  POST /login-otp-request  ·  POST /verify-otp-login  ·  POST /google  ·  POST /facebook  ·  POST /select-account  ·  POST /reset-password  ·  GET /invitation  ·  POST /invitation/accept  ·  PUT /change-password
### billing
GET /details  ·  GET /charges  ·  PUT /details
### blocked-contacts
GET /  ·  DELETE /:waId
### bot
POST /flows  ·  GET /flows  ·  GET /flows/:flowId  ·  POST /flows/:flowId/duplicate  ·  POST /flows/:flowId/upload-media  ·  POST /flows/:flowId/trigger-conversation  ·  POST /flows/import  ·  POST /webhook/test  ·  PUT /flows/:flowId/save  ·  PATCH /flows/:flowId  ·  DELETE /flows/:flowId  ·  GET /chatbot-settings  ·  PUT /chatbot-settings
### business-hours
GET /  ·  PUT /
### calling
GET /settings  ·  PATCH /settings  ·  GET /permissions  ·  GET /readiness  ·  GET /calls  ·  GET /calls/:id  ·  POST /initiate  ·  POST /calls/:id/answer  ·  POST /calls/:id/end  ·  POST /_simulate/incoming
### campaign-simulation
GET /  ·  GET /runs/:id  ·  POST /runs
### campaigns
GET /overview/limits  ·  GET /overview/stats  ·  GET /export  ·  GET /  ·  GET /:id  ·  GET /:id/recipients  ·  PATCH /:id  ·  POST /  ·  POST /audience/counts  ·  POST /audience/invalid-contacts  ·  POST /:id/schedule  ·  POST /:id/send-now  ·  POST /:id/recipients/resend-failed  ·  POST /:id/recipients/:contactId/resend  ·  DELETE /:id
### canned-responses
GET /  ·  PATCH /:id  ·  POST /  ·  DELETE /:id
### order-automations
GET /settings  ·  PUT /settings  ·  GET /templates  ·  POST /templates/provision  ·  GET /automation-templates  ·  PUT /automation-templates
### chatbot-templates
GET /
### checkout
GET /settings  ·  PUT /settings  ·  GET /address-flow  ·  POST /address-flow/provision
### connectors/api
GET /scopes  ·  GET /tokens  ·  GET /logs  ·  GET /usage  ·  GET /limits  ·  POST /tokens  ·  DELETE /tokens/:id
### connectors/webhooks
GET /events  ·  GET /numbers  ·  GET /logs  ·  GET /  ·  POST /  ·  PATCH /:id  ·  DELETE /:id
### contact-attribute-materials
GET /names  ·  GET /:id  ·  GET /  ·  PATCH /:id  ·  POST /  ·  DELETE /:id
### contact-sources
GET /  ·  PATCH /:id  ·  POST /  ·  DELETE /:id
### contacts
GET /  ·  GET /:id  ·  PATCH /:id  ·  POST /  ·  POST /bulk-delete  ·  POST /import/validate  ·  POST /import  ·  POST /export  ·  DELETE /:id
### conversation-notes
GET /  ·  GET /:id  ·  PATCH /:id  ·  POST /  ·  DELETE /:id
### conversation-tags
GET /  ·  GET /:id  ·  PATCH /:id  ·  POST /  ·  DELETE /:id
### conversations
GET /summary  ·  GET /  ·  GET /:id  ·  GET /:id/transcript  ·  GET /:id/ai-summary  ·  POST /:id/ai-summary/regenerate  ·  PATCH /:id  ·  POST /  ·  POST /:id/read  ·  POST /:id/unread  ·  POST /:id/tags  ·  POST /:id/assign  ·  POST /:id/pin  ·  POST /:id/unpin  ·  POST /:id/block  ·  POST /:id/unblock  ·  DELETE /:id/tags/:tag  ·  POST /:id/call  ·  POST /:id/typing
### connectors/creem
GET /status  ·  GET /setup  ·  POST /connect  ·  POST /recheck  ·  POST /disconnect  ·  GET /return  ·  POST /webhook
### payments/creem
GET /summary  ·  GET /requests  ·  GET /requests/:id  ·  GET /requests/:id/qr  ·  GET /transactions  ·  PATCH /requests/:id  ·  POST /requests  ·  POST /requests/:id/send  ·  POST /requests/:id/close  ·  POST /requests/:id/refresh  ·  POST /transactions/:id/refund
### dashboard
GET /overview
### drips
GET /names  ·  GET /  ·  POST /  ·  GET /:id  ·  PATCH /:id  ·  DELETE /:id
### feature-flags
GET /  ·  GET /:id  ·  PATCH /:id  ·  PATCH /:id/toggle  ·  POST /evaluate  ·  POST /  ·  DELETE /:id
### connectors/google
GET /connect  ·  GET /callback  ·  GET /status  ·  GET /access-token  ·  POST /disconnect  ·  POST /sheets/metadata  ·  POST /sheets/read  ·  POST /sheets/append  ·  POST /sheets/update
### groups
GET /  ·  POST /sync  ·  GET /:id  ·  POST /  ·  PUT /:id  ·  GET /:id/messages  ·  POST /:id/messages  ·  POST /:id/media  ·  POST /:id/template  ·  GET /:id/pins  ·  GET /:id/messages/:messageId/media  ·  POST /:id/messages/:messageId/pin  ·  POST /:id/messages/:messageId/unpin  ·  POST /:id/messages/:messageId/read  ·  DELETE /:id/participants  ·  GET /:id/invite-link  ·  POST /:id/invite-link/reset  ·  GET /:id/join-requests  ·  POST /:id/join-requests/approve  ·  POST /:id/join-requests/reject  ·  DELETE /:id
### connectors/hubspot
GET /connect  ·  GET /callback  ·  GET /status  ·  POST /disconnect  ·  POST /sync  ·  POST /webhook  ·  POST /workflow-action
### backups
POST /export  ·  POST /import  ·  POST /import-chat
### analytics/inbox
GET /filters  ·  GET /overview  ·  GET /charts  ·  GET /messages  ·  GET /operator-performance  ·  GET /export  ·  GET /report-schedules  ·  POST /report-schedules  ·  PUT /report-schedules/:id  ·  DELETE /report-schedules/:id
### knowledge-bases
GET /  ·  POST /  ·  DELETE /categories/:categoryId  ·  PATCH /entries/:entryId  ·  DELETE /entries/:entryId  ·  GET /:id  ·  PATCH /:id  ·  DELETE /:id  ·  POST /:id/categories  ·  GET /:id/entries  ·  POST /:id/entries  ·  POST /:id/entries/from-messages
### landing-notifications
POST /subscribe  ·  POST /unsubscribe  ·  POST /forget  ·  POST /send
### media-materials
GET /:type/titles  ·  GET /:type  ·  GET /:id  ·  PATCH /:id  ·  POST /upload/:type  ·  DELETE /:id
### message-templates
GET /names  ·  GET /  ·  GET /:id  ·  PATCH /:id  ·  POST /  ·  POST /import  ·  POST /sync  ·  DELETE /:id
### messages
GET /  ·  GET /pins  ·  GET /:messageId/media  ·  POST /  ·  POST /batch  ·  POST /:messageId/retry  ·  POST /:messageId/react  ·  POST /:messageId/pin  ·  POST /:messageId/unpin
### notification-materials
GET /names  ·  GET /:id  ·  GET /  ·  PATCH /:id  ·  POST /  ·  DELETE /:id
### notification-preferences
GET /  ·  PATCH /
### notifications
GET /  ·  GET /unread-count  ·  POST /_simulate  ·  PATCH /read-all  ·  PATCH /read  ·  PATCH /:id  ·  DELETE /  ·  DELETE /:id
### orders
GET /  ·  POST /export  ·  PATCH /:id/status  ·  POST /:id/payment-request  ·  POST /:id/refresh-payment  ·  POST /:id/refund  ·  POST /:id/cod-collected
### otp
GET /is-email-verified  ·  POST /send  ·  POST /verify
### payments/razorpay
GET /summary  ·  GET /requests  ·  GET /requests/:id  ·  GET /requests/:id/qr  ·  GET /transactions  ·  PATCH /requests/:id  ·  POST /requests  ·  POST /requests/:id/send  ·  POST /requests/:id/close  ·  POST /requests/:id/refresh  ·  POST /transactions/:id/refund
### products
GET /:id  ·  GET /  ·  PATCH /:id  ·  POST /  ·  DELETE /:id
### public
GET /openapi.json  ·  GET /connector-test  ·  GET /contacts  ·  GET /contacts/:id  ·  POST /contacts  ·  PATCH /contacts/:id  ·  DELETE /contacts/:id  ·  GET /message-templates  ·  GET /message-templates/:id  ·  GET /conversations  ·  GET /conversations/:id  ·  GET /conversations/:id/transcript  ·  PATCH /conversations/:id  ·  POST /conversations/:id/read  ·  POST /conversations/:id/pin  ·  POST /conversations/:id/unpin  ·  POST /conversations/:id/assign  ·  GET /messages  ·  GET /messages/:messageId/media  ·  POST /messages/send  ·  POST /media  ·  GET /operators  ·  GET /teams  ·  GET /campaigns  ·  POST /campaigns  ·  GET /campaigns/overview/limits  ·  GET /campaigns/overview/stats  ·  GET /campaigns/:id  ·  POST /campaigns/:id/send-now  ·  POST /campaigns/:id/schedule  ·  GET /analytics/inbox/filters  ·  GET /analytics/inbox/overview  ·  GET /analytics/inbox/charts  ·  GET /analytics/inbox/messages  ·  GET /analytics/inbox/operator-performance  ·  GET /analytics/whatsapp-calls/filters  ·  GET /analytics/whatsapp-calls/overview  ·  GET /analytics/whatsapp-calls/charts  ·  GET /analytics/whatsapp-calls/agent-performance
### push
POST /subscribe  ·  POST /unsubscribe  ·  POST /test  ·  POST /actions/mark-read
### connectors/razorpay
GET /status  ·  GET /setup  ·  POST /connect  ·  POST /recheck  ·  POST /disconnect  ·  POST /webhook
### r (short-link redirect, public)
GET /:code
### rules
GET /  ·  GET /:ruleId  ·  PATCH /:ruleId  ·  PATCH /:ruleId/toggle  ·  POST /  ·  POST /:ruleId/duplicate  ·  DELETE /:ruleId
### segments
GET /  ·  GET /:id/contacts  ·  GET /:id  ·  PATCH /:id  ·  POST /  ·  POST /preview  ·  POST /feedback  ·  DELETE /:id/contacts/:contactId  ·  DELETE /:id
### sequences
GET /names  ·  GET /  ·  POST /  ·  GET /:id  ·  PATCH /:id  ·  DELETE /:id
### (settings router mounts whatsapp-business-account below)

### connectors/shopify
GET /install  ·  GET /connect  ·  GET /reconnect  ·  GET /callback  ·  POST /claim  ·  POST /webhook  ·  POST /compliance/customers/data-request  ·  POST /compliance/customers/redact  ·  POST /compliance/shop/redact  ·  GET /status  ·  POST /disconnect  ·  GET /orders  ·  GET /abandoned-checkouts  ·  GET /stats  ·  GET /settings  ·  PUT /settings  ·  GET /templates  ·  POST /templates/provision  ·  GET /automation-templates  ·  PUT /automation-templates  ·  GET /addon  ·  POST /addon  ·  POST /addon/verify  ·  POST /addon/cancel
### subscriptions
POST /webhook  ·  POST /creem-webhook  ·  GET /plans  ·  GET /access  ·  GET /entitlements  ·  GET /current  ·  GET /usage  ·  GET /payment-method  ·  GET /payments  ·  POST /  ·  POST /change  ·  POST /verify-creem-payment  ·  POST /verify-shopify-payment  ·  GET /creem-portal  ·  POST /change/cancel  ·  POST /cancel  ·  GET /payments/:paymentId/invoice-url  ·  GET /payments/:paymentId/invoice  ·  POST /verify-payment
### tags
GET /names  ·  GET /  ·  PATCH /:id  ·  POST /  ·  DELETE /:id
### team-assignment-materials
GET /names  ·  GET /:id  ·  GET /  ·  PATCH /:id  ·  POST /  ·  DELETE /:id
### team-inbox-settings
GET /  ·  PATCH /
### teams
GET /names  ·  GET /  ·  GET /:teamId  ·  PATCH /:teamId  ·  POST /  ·  POST /:teamId/members  ·  DELETE /:teamId  ·  DELETE /:teamId/members/:userId
### template-catalog
GET /industries  ·  GET /:id  ·  GET /
### text-materials
GET /titles  ·  GET /:id  ·  GET /  ·  PATCH /:id  ·  POST /  ·  DELETE /:id
### 2fa
GET /status  ·  POST /send-email-otp  ·  POST /preverify-email  ·  POST /setup-totp  ·  POST /verify-totp  ·  POST /verify-email-otp  ·  POST /disable
### uploads
POST /  ·  POST /batch
### user-assignment-materials
GET /names  ·  GET /:id  ·  GET /  ·  PATCH /:id  ·  POST /  ·  DELETE /:id
### users
GET /names  ·  GET /  ·  GET /:id  ·  PATCH /:id  ·  POST /  ·  POST /:id/reset-password  ·  POST /:id/logout-sessions  ·  POST /transfer-ownership  ·  POST /profile-picture  ·  DELETE /profile-picture  ·  DELETE /:id
### webhooks
GET /whatsapp  ·  POST /whatsapp
### settings/whatsapp-business-account
GET /  ·  GET /channel-status  ·  GET /catalog  ·  GET /catalog/products  ·  GET /catalog/sets  ·  POST /catalog/connect  ·  DELETE /catalog  ·  POST /embedded-signup  ·  POST /sync-app-data  ·  PUT /  ·  POST /  ·  POST /profile-picture  ·  POST /profile-picture/sync  ·  POST /profile/sync  ·  DELETE /profile-picture  ·  DELETE /
### analytics/whatsapp-calls
GET /filters  ·  GET /overview  ·  GET /charts  ·  GET /agent-performance  ·  GET /export  ·  GET /report-schedules  ·  POST /report-schedules  ·  PUT /report-schedules/:id  ·  DELETE /report-schedules/:id
### whatsapp-flows
GET /published  ·  GET /:id  ·  GET /  ·  PATCH /:id  ·  POST /sync  ·  POST /  ·  DELETE /:id

### Additions in OmniConnect (not in reference)
- `GET /auth/me` → `{ user, business, roles }`; `POST /auth/logout`.
- `GET /health` (public) → `{ status: "ok" }`.

### Calling — WebRTC audio (added 2026-12-08)
- Call objects include `contact_id`, `offer_sdp` (inbound, while ringing), `answer_sdp` (outbound, once Meta answers).
- `POST /calling/initiate` accepts `sdp` (browser offer) → Meta `action: connect`; 138006 → permission request sent instead (no call row).
- `POST /calling/calls/{id}/answer` accepts `sdp` (browser answer) → Meta `pre_accept` then `accept`.
- `call.updated` realtime payload carries the SDPs; if it would exceed 8 KB they are dropped and `sdp_omitted: true` is set — clients then `GET /calling/calls/{id}`.

### Plan limits (added 2026-12-08)
- Cap reached → 403 `{ data: { code: "PLAN_LIMIT_REACHED", feature, limit, used } }`; feature not in plan → 403 `PLAN_UPGRADE_REQUIRED`; trial expired → 402 `SUBSCRIPTION_REQUIRED`.
- Enforced: seats (users/invitations), campaigns per month (send-now/schedule, incl. public API), contacts (create + import), segments, knowledge base writes, plus the earlier chatbot/webhook/integration/API limits.
