import { NextResponse } from "next/server";
import type { z } from "zod";
import { fieldErrors, leadMetaSchema } from "./schemas";
import { MIN_FILL_MS, clientIp, deliverLead, rateLimit, turnstileEnabled, verifyTurnstile, type LeadType } from "./lead-delivery";

/**
 * Shared handler for lead forms:
 * 1. per-IP rate limit, 2. parse JSON, 3. spam checks (honeypot, fill time),
 * 4. validate with zod, 5. optional Turnstile, 6. log and forward to
 * LEADS_WEBHOOK_URL when set. Webhook failures are logged, never surfaced:
 * the visitor still gets a success response.
 */
export async function handleLead<T extends z.ZodType>(req: Request, schema: T, kind: LeadType) {
  const now = Date.now();
  const ip = clientIp(req);

  const limit = rateLimit(`${kind}:${ip}`, now);
  if (!limit.ok) {
    return NextResponse.json(
      { ok: false, message: "Too many submissions. Please wait a minute and try again." },
      { status: 429, headers: { "Retry-After": String(limit.retryAfter) } },
    );
  }

  let body: unknown;
  try {
    body = await req.json();
  } catch {
    return NextResponse.json({ ok: false, message: "Send the form as JSON." }, { status: 400 });
  }

  const raw = (body && typeof body === "object" ? body : {}) as Record<string, unknown>;
  const { _meta, ...fields } = raw;
  const meta = leadMetaSchema.safeParse(_meta ?? {});
  const m = meta.success ? meta.data : {};

  // Honeypot: pretend it worked so bots learn nothing.
  if (m.hp) {
    console.warn(`[lead:${kind}] dropped: honeypot filled (ip ${ip})`);
    return NextResponse.json({ ok: true, id: crypto.randomUUID() }, { status: 201 });
  }

  if (!m.startedAt || now - m.startedAt < MIN_FILL_MS) {
    console.warn(`[lead:${kind}] rejected: submitted too fast (ip ${ip})`);
    return NextResponse.json(
      { ok: false, message: "That was very quick. Please check your details and send the form again." },
      { status: 400 },
    );
  }

  const parsed = schema.safeParse(fields);
  if (!parsed.success) {
    return NextResponse.json(
      { ok: false, message: "Some fields need attention.", errors: fieldErrors(parsed.error) },
      { status: 422 },
    );
  }

  if (turnstileEnabled() && !(await verifyTurnstile(m.turnstileToken, ip))) {
    return NextResponse.json(
      { ok: false, message: "We couldn't verify you're human. Complete the check and try again.", errors: { turnstile: "Complete the verification" } },
      { status: 400 },
    );
  }

  const id = crypto.randomUUID();
  const payload = {
    type: kind,
    id,
    submittedAt: new Date(now).toISOString(),
    source: "omniconnect-website" as const,
    lead: parsed.data,
    context: { page: m.page, referrer: m.referrer, utm: m.utm },
  };

  const result = await deliverLead(payload);
  if (result.skipped) {
    console.info(`[lead:${kind}]`, JSON.stringify(payload));
  } else if (result.delivered) {
    console.info(`[lead:${kind}] delivered ${id} to webhook`);
  } else {
    // Keep the full lead in the log so it can be recovered by hand.
    console.error(`[lead:${kind}] webhook delivery failed (${result.error}); lead kept in log:`, JSON.stringify(payload));
  }

  return NextResponse.json({ ok: true, id }, { status: 201 });
}
