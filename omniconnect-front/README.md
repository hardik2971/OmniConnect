# OmniConnect platform

The logged-in OmniConnect dashboard: a multi-tenant WhatsApp Business automation app with a
team inbox, campaigns, chatbots, rules, drips and sequences, contacts and segments, message
templates, WhatsApp Flows, groups, calling, commerce, connectors, analytics, billing and
settings.

It talks to the OmniConnect Laravel API described in `../docs/API_CONTRACT.md`.

## Stack

- Next.js 16 (App Router, `cacheComponents`), React 19, TypeScript
- Tailwind CSS v4 (CSS-first tokens in `src/app/globals.css`), light and dark themes via `next-themes`
- TanStack Query + axios, zustand (persisted session), react-hook-form + zod
- framer-motion, lucide-react, sonner, recharts, `@xyflow/react` (chatbot builder)
- laravel-echo + pusher-js for Laravel Reverb realtime

## Getting started

```bash
cp .env.example .env.local   # then fill in the values
npm install
npm run dev                  # http://localhost:3001
```

The API must be reachable at `NEXT_PUBLIC_API_URL` (default `http://localhost:8000/api/v1`).

### Environment

| Variable | Purpose |
|---|---|
| `NEXT_PUBLIC_API_URL` | Base URL of the API, including `/api/v1` |
| `NEXT_PUBLIC_REVERB_APP_KEY` | Reverb app key. Leave empty to turn realtime off (the app falls back to polling/refetching) |
| `NEXT_PUBLIC_REVERB_HOST` / `_PORT` / `_SCHEME` | Reverb websocket server |
| `NEXT_PUBLIC_WEBSITE_URL` | Marketing site, used for terms/privacy/pricing links |
| `NEXT_PUBLIC_META_APP_ID` / `_CONFIG_ID` / `_GRAPH_VERSION` | Optional: Meta Embedded Signup for connecting a WhatsApp number |
| `NEXT_PUBLIC_VAPID_PUBLIC_KEY` | Optional: Web Push for browser notifications |
| `NEXT_PUBLIC_SUPPORT_EMAIL` | Support address shown in Help |

No secrets belong in this repo; every variable above is public by design.

## Scripts

| Script | What it does |
|---|---|
| `npm run dev` | Dev server on port 3001 |
| `npm run build` | Production build (also type-checks) |
| `npm run start` | Serve the production build on port 3001 |
| `npm run lint` | ESLint (flat config, `eslint-config-next`) |

## Structure

```
src/
├── app/
│   ├── (auth)/            signin, signup, forgot-password
│   ├── auth/              verify (2FA), accounts (workspace picker)
│   ├── accept-invite/     team invitation
│   ├── onboarding/        first-run setup
│   ├── (app)/             everything behind the sidebar shell
│   │   ├── dashboard, inbox, groups, calling, notifications
│   │   ├── contacts (+ segments, attributes, import)
│   │   ├── campaigns (+ new, scheduled, details, templates, templates/your, templates/new)
│   │   ├── automations (rules, chatbots, chatbots/builder, drips, sequences, whatsapp-flows)
│   │   ├── knowledge-base, commerce/*, connectors/*, analytics/*
│   │   └── billing/*, settings/*, help
│   ├── layout.tsx         fonts + providers
│   └── globals.css        design tokens
├── proxy.ts               edge auth + role redirects (Next 16 "proxy", formerly middleware)
├── api/                   typed endpoint modules, one per contract group
├── components/
│   ├── ui/                primitives (Button, Input, Dialog, Menu, Tabs…)
│   ├── shared/            DataTable, CrudSection, ResourceFormDialog, StatCard, ChartCard…
│   ├── layout/            app shell, sidebar, topbar, command palette
│   └── <feature>/         feature screens
├── hooks/                 use-list, use-mutate, use-debounce
├── lib/                   http client, rbac, echo, utils
├── providers/             query/theme/motion providers, realtime bridge
├── store/                 zustand stores (auth, ui)
└── types/                 API + domain types
```

## How it fits together

- **Auth**: login returns a Sanctum token. It is stored in the persisted auth store and in the
  `oc_token` cookie (roles in `oc_roles`) so `src/proxy.ts` can redirect signed-out visitors and
  block routes a role cannot open. The client shell re-checks with `GET /auth/me`.
- **HTTP**: `src/lib/http.ts` adds `Authorization: Bearer`, unwraps the `{ success, message, data }`
  envelope, normalises paginated lists, and sends a 401 back to `/signin`.
- **Roles**: `src/lib/rbac.ts` maps the contract's roles to modules; the sidebar, command palette,
  proxy and page guard all read it.
- **Realtime**: `src/providers/realtime.tsx` joins `private-business.{id}` and fans out
  `conversation.updated`, `message.created`, `message.status`, `notification.created`,
  `call.updated` and `typing`. Without Reverb config it does nothing.

Ctrl+K (Cmd+K on macOS) opens the command palette anywhere in the app.
