/**
 * Cookie consent state, stored in the first-party `oc_consent` cookie.
 * Client-only helpers; read via `useConsent()` (useSyncExternalStore).
 */
import { useSyncExternalStore } from "react";

export const CONSENT_COOKIE = "oc_consent";
const MAX_AGE = 60 * 60 * 24 * 180; // 180 days
const VERSION = 1;

export type Consent = { v: number; necessary: true; analytics: boolean; updatedAt: string };

/** Fired on window to reopen the preferences panel (e.g. footer link). */
export const OPEN_CONSENT_EVENT = "oc:open-consent";

const listeners = new Set<() => void>();

function readRaw(): string {
  const match = document.cookie.split("; ").find((c) => c.startsWith(`${CONSENT_COOKIE}=`));
  return match ? match.slice(CONSENT_COOKIE.length + 1) : "";
}

export function parseConsent(raw: string): Consent | null {
  if (!raw) return null;
  try {
    const c = JSON.parse(decodeURIComponent(raw)) as Partial<Consent>;
    if (c.v !== VERSION || typeof c.analytics !== "boolean") return null;
    return { v: VERSION, necessary: true, analytics: c.analytics, updatedAt: String(c.updatedAt ?? "") };
  } catch {
    return null;
  }
}

export function saveConsent(analytics: boolean) {
  const value: Consent = { v: VERSION, necessary: true, analytics, updatedAt: new Date().toISOString() };
  const secure = window.location.protocol === "https:" ? "; Secure" : "";
  document.cookie = `${CONSENT_COOKIE}=${encodeURIComponent(JSON.stringify(value))}; Path=/; Max-Age=${MAX_AGE}; SameSite=Lax${secure}`;
  listeners.forEach((l) => l());
}

export function hasAnalyticsConsent() {
  return typeof document !== "undefined" && parseConsent(readRaw())?.analytics === true;
}

function subscribe(cb: () => void) {
  listeners.add(cb);
  return () => listeners.delete(cb);
}

/**
 * Raw cookie string on the client, `null` on the server so nothing
 * consent-dependent renders during prerender/hydration.
 */
export function useConsentRaw() {
  return useSyncExternalStore<string | null>(subscribe, readRaw, () => null);
}
