# OmniConnect — Marketing Website

Public marketing site for **OmniConnect**, the WhatsApp Business platform built on the official
WhatsApp Cloud API (Meta Embedded Signup): shared team inbox, WhatsApp Business calling in the browser,
broadcast campaigns, no-code chatbots and WhatsApp Flows, keyword auto-replies and sequences, an AI agent
(Gemini, OpenAI or Claude), catalogue and in-chat payments (Razorpay, Creem), integrations (Shopify,
HubSpot, Google Sheets) and a public REST API with webhooks.

The product app is a separate deployment. This site only links to it via `NEXT_PUBLIC_APP_URL`
(`/signup`, `/signin`).

## Stack

- Next.js 16 (App Router, Cache Components / PPR, Turbopack) and React 19, TypeScript
- Tailwind CSS v4 (tokens in `app/globals.css`, compiled via `@tailwindcss/turbopack`)
- framer-motion (client islands only), lucide-react icons, zod validation
- `next/font` (Bricolage Grotesque for display, Instrument Sans for text), `next/image`, `next/og`

## Getting started

```bash
npm install
cp .env.example .env.local
npm run dev          # http://localhost:3000
```

| Script              | What it does                    |
| ------------------- | ------------------------------- |
| `npm run dev`       | Dev server on port 3000         |
| `npm run build`     | Production build                |
| `npm run start`     | Serve the build on port 3000    |
| `npm run lint`      | ESLint (next core-web-vitals)   |
| `npm run typecheck` | `tsc --noEmit` (run `npx next typegen` first on a fresh clone) |

### Environment

| Variable               | Purpose                                                                 |
| ---------------------- | ----------------------------------------------------------------------- |
| `NEXT_PUBLIC_SITE_URL` | Canonical origin for metadata, sitemap and JSON-LD                       |
| `NEXT_PUBLIC_APP_URL`  | OmniConnect app origin. Signup and login CTAs point here                 |
| `LEADS_WEBHOOK_URL`    | Optional, server-only. When set, every accepted contact-sales and book-demo lead is POSTed here as JSON (`{ type, id, submittedAt, source, lead, context }`) by `lib/lead-delivery.ts`, with a 4s timeout and one retry. Failures are logged with the full lead; the visitor still sees success. When unset, leads are only written to the server log |
| `LEADS_WEBHOOK_SECRET` | Optional, server-only. Adds `X-OmniConnect-Signature: sha256=<HMAC-SHA256 of the body>` to each webhook request |
| `NEXT_PUBLIC_TURNSTILE_SITE_KEY`, `TURNSTILE_SECRET_KEY` | Optional. Set both to show Cloudflare Turnstile on lead forms and verify it server-side |
| `NEXT_PUBLIC_GA_ID`, `NEXT_PUBLIC_CLARITY_ID` | Optional analytics, loaded only after the visitor accepts analytics cookies |

## Structure

```
app/
  (marketing)/            all public pages; shared Header/Footer layout + template.tsx page transition
    page.tsx              home
    features/             index, 6 dedicated feature pages, [slug] for the rest
    solutions/            index, marketing/sales/support, [slug] for industries
    pricing/              the single Pro plan (monthly/yearly, USD/INR/EUR), what's included, Meta rates, FAQ
    integrations/         index, library (filterable), overview, [slug]
    resources/            blog (+ [slug]), customers, chatbot-library, ebooks
    roi-calculator/ about/ careers/ contact-sales/ book-a-demo/ book-demo (redirect)
    legal/[doc]/          privacy, terms, refund, cookies
  api/contact-sales, api/book-demo   lead route handlers (lib/leads.ts): rate limit, honeypot + fill-time check,
                                     zod validation, optional Turnstile, then log and forward to LEADS_WEBHOOK_URL
  sitemap.ts robots.ts opengraph-image.tsx twitter-image.tsx not-found.tsx
components/
  ui/          Button, Container, Section, Reveal, JsonLd, icons, CheckList, MotionProvider
  layout/      Header (mega menu, sticky blur, mobile drawer), Footer
  marketing/   page templates (FeaturePage, SolutionPage), PageHero, PricingCards, Faq, ROI calculator...
  visuals/     HeroChat, FlowBuilder, StatCounter, LogoMarquee, feature mock UIs
  forms/       ContactForm, BookDemoForm and field primitives
content/       typed copy: features, solutions, plans, integrations, blog, legal, resources, nav, footer, home
lib/           site config, SEO/JSON-LD builders, zod schemas, lead handler, utils
```

## Adding content

- **Feature**: add an entry to `content/features.ts`. It is served by `features/[slug]` and the
  sitemap automatically. Add a folder only if it needs a bespoke page (then list it in
  `dedicatedFeatureSlugs`).
- **Industry**: add to `content/solutions.ts` with `kind: "industry"`.
- **Integration / blog post / legal doc**: add to the matching file in `content/`. Only list
  capabilities and integrations the OmniConnect platform actually ships.
- **Pricing**: `content/plans.ts` mirrors `omniconnect-api/app/Services/Subscriptions/PlanCatalog.php`
  (one plan, `pro`, monthly or yearly). Signup CTAs pass `plan=pro&cycle=monthly|yearly` via
  `getSignupUrl()`; the app maps `yearly` to its `annual` cycle.
- **Redirects**: legacy and retired paths are permanent redirects in `next.config.ts`.

## Design notes

- Brand: deep lagoon (`#052b26`) surfaces, emerald `#10a37f` (matches the app's primary) and a
  violet "volt" accent `#6d4aff` used for automation and AI (the app renders bot messages in violet).
- Signature shape: the chat-bubble corner (`.bubble` / `.bubble-r`), and the read-receipt double tick
  as the list marker.
- Motion: one orchestrated hero (live chat), scroll reveals, flow-builder connectors, count-up stats,
  CSS marquee, animated pricing toggle, page-enter transition. Everything honours
  `prefers-reduced-motion` (`MotionConfig reducedMotion="user"` plus a global CSS rule).

## Before launch

- Replace placeholder metrics, testimonials, contact details and social links with real ones.
- Have counsel review `content/legal.ts`.
- Set `LEADS_WEBHOOK_URL` (and `LEADS_WEBHOOK_SECRET`) so leads reach your CRM or inbox, and configure Turnstile and analytics IDs if wanted.
