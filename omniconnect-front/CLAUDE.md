# OmniConnect platform — conventions

Next.js 16 App Router + React 19 + TypeScript + Tailwind v4 (CSS-first, no tailwind config).
This Next version has breaking changes: read `node_modules/next/dist/docs/` before using a
Next API you are unsure of. Middleware is called **proxy** (`src/proxy.ts`).
`cacheComponents` is on: any client component calling `useSearchParams` must sit under a
`<Suspense>` boundary in its `page.tsx`.

The API contract is `../docs/API_CONTRACT.md` — every call must map to an endpoint there.

## Rules
- Brand is **OmniConnect**. Copy is sentence case, plain verbs, no all-caps labels.
- Colours only via tokens in `src/app/globals.css` (`bg-surface`, `text-muted`, `bg-primary`,
  `text-accent`, `bg-lagoon`, `*-soft` tones…). Never hardcode hex in TSX.
- Fonts: `font-display` (Bricolage Grotesque) for headings/numbers, Geist for body.
- Motion: framer-motion, wrapped in `<MotionConfig reducedMotion="user">`. Use
  `Stagger`/`StaggerItem`, `AnimatedCounter`, `layoutId` pills. Keep motion purposeful.
- Ids in URLs go in the query string (`/campaigns/details?id=…`), not dynamic segments.

## Layers
- `src/lib/http.ts` — the only axios client. Adds `Authorization: Bearer`, unwraps the
  `{ success, message, data }` envelope, normalises paginated lists to `{ items, pagination }`,
  throws `ApiError` (status, 422 `errors`), and on 401 clears the session → `/signin`.
- `src/api/*.api.ts` — typed endpoint modules. `crud(base)` builds standard REST resources.
- `src/hooks/use-list.ts` (paginated/search lists), `use-mutate.ts` (mutation + toast + invalidate).
- `src/store/auth-store.ts` — persisted session (token, user, business, roles). Token is also in
  the `oc_token` cookie (and roles in `oc_roles`) for the proxy.
- `src/lib/rbac.ts` — role → module map, route → module map, used by proxy, shell and sidebar.
- `src/lib/echo.ts` + `src/providers/realtime.tsx` — Reverb; no-ops when `NEXT_PUBLIC_REVERB_APP_KEY` is empty. Subscribe with `onRealtime(event, fn)`.

## Building blocks (`src/components`)
- `ui/` primitives: Button, Input/Textarea/Select/Field, Switch/Checkbox, Badge/StatusBadge,
  Card, Skeleton, Avatar, Dialog/Sheet, Menu, Tabs, Progress.
- `shared/`: PageHeader, DataTable, CrudSection/CrudPage, ResourceFormDialog (config fields),
  SettingsFormCard, StatCard, ChartCard, DateRange, EmptyState/ErrorState, `confirm()`,
  ChipInput, CopyButton, SubNav, Stagger.
- Feature UIs live in `components/<feature>/`; `app/**/page.tsx` exports `metadata` and renders the view.

## Commands
`npm run dev` (port 3001) · `npm run build` · `npm run lint`. No test runner is configured.
