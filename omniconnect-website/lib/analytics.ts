/**
 * Typed analytics events. `track()` is a no-op unless the visitor accepted
 * analytics cookies AND GA4 and/or Clarity is configured and loaded.
 */
import { hasAnalyticsConsent } from "./consent";

export const GA_ID = process.env.NEXT_PUBLIC_GA_ID ?? "";
export const CLARITY_ID = process.env.NEXT_PUBLIC_CLARITY_ID ?? "";
export const analyticsConfigured = Boolean(GA_ID || CLARITY_ID);

export type AnalyticsEvent =
  | { name: "cta_click"; params: { label: string; href: string; location: string } }
  | { name: "generate_lead"; params: { form: "contact-sales" | "book-demo" } };

type Gtag = (...args: unknown[]) => void;
type Clarity = (...args: unknown[]) => void;

declare global {
  interface Window {
    gtag?: Gtag;
    dataLayer?: unknown[];
    clarity?: Clarity;
  }
}

export function track<E extends AnalyticsEvent>(name: E["name"], params: E["params"]) {
  if (typeof window === "undefined" || !analyticsConfigured || !hasAnalyticsConsent()) return;
  try {
    window.gtag?.("event", name, params);
    window.clarity?.("event", name);
  } catch {
    /* analytics must never break the page */
  }
}

/** Remove analytics cookies after consent is withdrawn. */
export function clearAnalyticsCookies() {
  const host = window.location.hostname;
  const domains = ["", host, `.${host}`, `.${host.split(".").slice(-2).join(".")}`];
  for (const c of document.cookie.split("; ")) {
    const name = c.split("=")[0];
    if (/^(_ga|_gid|_gat|_clck|_clsk|CLID|ANONCHK|MR|MUID|SM)/.test(name)) {
      for (const d of domains) {
        document.cookie = `${name}=; Path=/; Max-Age=0${d ? `; Domain=${d}` : ""}`;
      }
    }
  }
}
