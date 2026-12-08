# OmniConnect website — notes for Claude

@AGENTS.md

- Marketing site only. The product app is external: link to it with `site.app.*` / `getSignupUrl()` from `lib/site.ts`. Never hardcode app URLs.
- Next.js 16 with `cacheComponents: true`. Do not call `new Date()` / `Date.now()` / `Math.random()` while rendering (prerender errors); use `site.lastUpdated` or do it in an event handler. Dynamic routes must return at least one param from `generateStaticParams`; `dynamicParams` is not available, call `notFound()` instead.
- Server components by default. Add `"use client"` only for interactive or animated islands (`components/visuals/*`, header, pricing toggle, forms, ROI calculator, integrations filter).
- Copy and data live in typed files under `content/`; pages read from them. Keep copy sentence case, no all-caps eyebrows, no arrows appended to links.
- Design tokens are in `app/globals.css` (`@theme`). Use `lagoon-*`, `brand-*`, `volt-*`, `paper`, `ink`, `muted`, `line` and the `.bubble`/`.bubble-r`/`.lagoon`/`.glass` classes rather than raw hex.
- Every page exports metadata via `buildMetadata()` from `lib/seo.ts`; add JSON-LD with `<JsonLd>`.
- Forms validate with the zod schemas in `lib/schemas.ts` on both client and server (`lib/leads.ts`). Leads are delivered by `lib/leads.ts` + `lib/lead-delivery.ts` (optional `LEADS_WEBHOOK_URL`, honeypot/fill-time/rate-limit, optional Turnstile). Analytics load only after cookie consent (`components/consent/consent-manager.tsx`); fire events with `track()` from `lib/analytics.ts`.
- Before finishing: `npm run lint` and `npm run build` must pass with zero errors. Do not `git init` or commit unless asked.
