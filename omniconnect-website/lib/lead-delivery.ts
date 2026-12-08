import { createHmac } from "node:crypto";

/**
 * Server-only helpers for lead forms: webhook delivery, spam checks and
 * Cloudflare Turnstile verification. Imported by `lib/leads.ts` only.
 */

export type LeadType = "contact-sales" | "book-demo";

export type LeadContext = {
  page?: string;
  referrer?: string;
  utm?: Partial<Record<"source" | "medium" | "campaign" | "term" | "content", string>>;
};

export type LeadPayload = {
  type: LeadType;
  id: string;
  submittedAt: string;
  source: "omniconnect-website";
  lead: unknown;
  context: LeadContext;
};

const WEBHOOK_TIMEOUT_MS = 4000;
const RETRY_DELAY_MS = 500;

/**
 * POST the lead to LEADS_WEBHOOK_URL as JSON. One retry on network error,
 * timeout or non-2xx. Never throws: returns whether delivery succeeded so the
 * caller can log it. Signed with HMAC-SHA256 when LEADS_WEBHOOK_SECRET is set.
 */
export async function deliverLead(payload: LeadPayload): Promise<{ delivered: boolean; skipped?: boolean; error?: string }> {
  const url = process.env.LEADS_WEBHOOK_URL;
  if (!url) return { delivered: false, skipped: true };

  const body = JSON.stringify(payload);
  const headers: Record<string, string> = {
    "Content-Type": "application/json",
    "User-Agent": "OmniConnect-Website/1.0",
    "X-OmniConnect-Event": `lead.${payload.type}`,
    "X-OmniConnect-Delivery": payload.id,
  };
  const secret = process.env.LEADS_WEBHOOK_SECRET;
  if (secret) {
    headers["X-OmniConnect-Signature"] = `sha256=${createHmac("sha256", secret).update(body).digest("hex")}`;
  }

  let lastError = "";
  for (let attempt = 1; attempt <= 2; attempt++) {
    try {
      const res = await fetch(url, { method: "POST", headers, body, signal: AbortSignal.timeout(WEBHOOK_TIMEOUT_MS), cache: "no-store" });
      if (res.ok) return { delivered: true };
      lastError = `HTTP ${res.status}`;
      // 4xx other than 408/429 will not get better on retry.
      if (res.status >= 400 && res.status < 500 && res.status !== 408 && res.status !== 429) break;
    } catch (err) {
      lastError = err instanceof Error ? `${err.name}: ${err.message}` : String(err);
    }
    if (attempt === 1) await new Promise((r) => setTimeout(r, RETRY_DELAY_MS));
  }
  return { delivered: false, error: lastError };
}

/* ------------------------------------------------------------------ */
/* Rate limiting: simple in-memory sliding window per IP.              */
/* Per-instance only; good enough to blunt bursts from a single host.  */
/* ------------------------------------------------------------------ */

const RATE_LIMIT = 5;
const RATE_WINDOW_MS = 60_000;
const hits = new Map<string, number[]>();

export function rateLimit(key: string, now: number): { ok: boolean; retryAfter: number } {
  const recent = (hits.get(key) ?? []).filter((t) => now - t < RATE_WINDOW_MS);
  if (recent.length >= RATE_LIMIT) {
    hits.set(key, recent);
    return { ok: false, retryAfter: Math.ceil((RATE_WINDOW_MS - (now - recent[0])) / 1000) };
  }
  recent.push(now);
  hits.set(key, recent);
  // Keep the map bounded.
  if (hits.size > 5000) {
    for (const [k, v] of hits) if (!v.length || now - v[v.length - 1] >= RATE_WINDOW_MS) hits.delete(k);
  }
  return { ok: true, retryAfter: 0 };
}

export function clientIp(req: Request): string {
  const fwd = req.headers.get("x-forwarded-for");
  if (fwd) return fwd.split(",")[0].trim();
  return req.headers.get("cf-connecting-ip") ?? req.headers.get("x-real-ip") ?? "unknown";
}

/** Humans take a few seconds to fill a form; most bots do not. */
export const MIN_FILL_MS = 3000;

/* ------------------------------------------------------------------ */
/* Cloudflare Turnstile                                                */
/* ------------------------------------------------------------------ */

export function turnstileEnabled() {
  return Boolean(process.env.TURNSTILE_SECRET_KEY && process.env.NEXT_PUBLIC_TURNSTILE_SITE_KEY);
}

export async function verifyTurnstile(token: string | undefined, ip: string): Promise<boolean> {
  if (!token) return false;
  try {
    const form = new URLSearchParams({ secret: process.env.TURNSTILE_SECRET_KEY ?? "", response: token });
    if (ip !== "unknown") form.set("remoteip", ip);
    const res = await fetch("https://challenges.cloudflare.com/turnstile/v0/siteverify", {
      method: "POST",
      body: form,
      signal: AbortSignal.timeout(5000),
      cache: "no-store",
    });
    const json = (await res.json()) as { success?: boolean };
    return json.success === true;
  } catch (err) {
    console.error("[lead] Turnstile verification failed to run:", err);
    return false;
  }
}
