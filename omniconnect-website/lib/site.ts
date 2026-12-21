/**
 * Central site configuration. The OmniConnect app (auth, dashboard, billing)
 * lives at a separate URL; this marketing site only links out to it.
 */
const SITE_URL = (process.env.NEXT_PUBLIC_SITE_URL ?? "http://localhost:3000").replace(/\/$/, "");
const APP_URL = (process.env.NEXT_PUBLIC_APP_URL ?? "http://localhost:3001").replace(/\/$/, "");

export const site = {
  name: "OmniConnect",
  legalName: "Infidec",
  tagline: "Every customer conversation, one connected workspace",
  description:
    "OmniConnect is the WhatsApp-first omnichannel platform for growing teams: one inbox for WhatsApp, Instagram, Messenger, Telegram, SMS, email and voice, with campaigns, chatbots, AI agents, Meta ads, commerce and CRM on the official WhatsApp Cloud API.",
  url: SITE_URL,
  appUrl: APP_URL,
  app: {
    login: `${APP_URL}/signin`,
    signup: `${APP_URL}/signup`,
  },
  docs: `${SITE_URL}/integrations/overview#api`,
  contactEmail: "infidec5@gmail.com",
  salesEmail: "infidec5@gmail.com",
  /** Empty hides the phone line on the contact pages. */
  phone: "+91 8128974378" as string,
  address: "C1-1207, Pragati Infra IT Park, Uttran, Surat, Gujarat 394105, India",
  social: {
    linkedin: "https://www.linkedin.com/",
    x: "https://x.com/",
    youtube: "https://www.youtube.com/",
    instagram: "https://www.instagram.com/",
  },
  /** Static "last updated" stamp for sitemap/legal pages (no runtime clock during prerender). */
  lastUpdated: "2026-12-01",
} as const;

/**
 * Build a signup URL that carries the chosen plan, billing cycle and the
 * on-page location of the CTA, so the app can preselect the plan.
 * The app sells one plan ("pro"); it maps cycle "yearly" to its "annual" cycle.
 */
export function getSignupUrl(opts?: { plan?: "pro"; cycle?: "monthly" | "yearly"; ref?: string }) {
  const params = new URLSearchParams();
  if (opts?.plan) params.set("plan", opts.plan);
  if (opts?.cycle) params.set("cycle", opts.cycle);
  if (opts?.ref) params.set("ref", opts.ref);
  const qs = params.toString();
  return qs ? `${site.app.signup}?${qs}` : site.app.signup;
}
