"use client";

import { useCallback, useEffect, useRef, useState } from "react";
import { getAttribution } from "@/lib/attribution";
import type { LeadMeta } from "@/lib/schemas";

const SITE_KEY = process.env.NEXT_PUBLIC_TURNSTILE_SITE_KEY ?? "";
const HONEYPOT = "website_url";

type TurnstileApi = {
  render: (el: HTMLElement, opts: Record<string, unknown>) => string;
  reset: (id?: string) => void;
  remove: (id: string) => void;
};
declare global {
  interface Window {
    turnstile?: TurnstileApi;
  }
}

let scriptPromise: Promise<void> | null = null;
function loadTurnstile() {
  if (window.turnstile) return Promise.resolve();
  scriptPromise ??= new Promise<void>((resolve, reject) => {
    const s = document.createElement("script");
    s.src = "https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit";
    s.async = true;
    s.onload = () => resolve();
    s.onerror = () => {
      scriptPromise = null;
      reject(new Error("Turnstile failed to load"));
    };
    document.head.appendChild(s);
  });
  return scriptPromise;
}

/**
 * Spam protection for lead forms: a honeypot field, the time the form was
 * opened (server rejects < 3s) and, when configured, a Cloudflare Turnstile
 * token. Render `fields` inside the form and send `meta(form)` as `_meta`.
 */
export function useLeadGuard() {
  const startedAt = useRef(0);
  const [token, setToken] = useState("");
  const widget = useRef<{ reset: () => void } | null>(null);

  useEffect(() => {
    startedAt.current = Date.now();
  }, []);

  const meta = useCallback(
    (form: HTMLFormElement): LeadMeta => {
      const hp = new FormData(form).get(HONEYPOT);
      return {
        hp: typeof hp === "string" && hp ? hp : undefined,
        startedAt: startedAt.current || undefined,
        turnstileToken: token || undefined,
        ...getAttribution(),
      };
    },
    [token],
  );

  const reset = useCallback(() => {
    setToken("");
    widget.current?.reset();
  }, []);

  const fields = (
    <>
      {/* Honeypot: invisible to people and assistive tech, tempting to bots. */}
      <div aria-hidden="true" className="absolute -left-[9999px] h-px w-px overflow-hidden">
        <label>
          Leave this field empty
          <input type="text" name={HONEYPOT} tabIndex={-1} autoComplete="off" defaultValue="" />
        </label>
      </div>
      {SITE_KEY && <Turnstile onToken={setToken} apiRef={widget} />}
    </>
  );

  return { fields, meta, reset, needsToken: Boolean(SITE_KEY), hasToken: Boolean(token) };
}

function Turnstile({ onToken, apiRef }: { onToken: (t: string) => void; apiRef: React.RefObject<{ reset: () => void } | null> }) {
  const el = useRef<HTMLDivElement>(null);
  const [failed, setFailed] = useState(false);

  useEffect(() => {
    let id: string | undefined;
    let cancelled = false;
    loadTurnstile()
      .then(() => {
        if (cancelled || !el.current || !window.turnstile) return;
        id = window.turnstile.render(el.current, {
          sitekey: SITE_KEY,
          action: "lead",
          theme: "light",
          size: "flexible",
          callback: (t: string) => onToken(t),
          "expired-callback": () => onToken(""),
          "error-callback": () => onToken(""),
        });
        apiRef.current = { reset: () => window.turnstile?.reset(id) };
      })
      .catch(() => !cancelled && setFailed(true));
    return () => {
      cancelled = true;
      if (id) window.turnstile?.remove(id);
      apiRef.current = null;
    };
  }, [onToken, apiRef]);

  return (
    <div className="sm:col-span-2">
      <div ref={el} className="min-h-[65px]" />
      {failed && <p className="mt-1.5 text-sm text-muted">The security check couldn&apos;t load. Disable content blockers for this page and reload.</p>}
    </div>
  );
}
