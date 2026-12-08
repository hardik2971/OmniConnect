"use client";

import Link from "next/link";
import Script from "next/script";
import { AnimatePresence, motion } from "framer-motion";
import { useEffect, useId, useRef, useState } from "react";
import { Cookie, X } from "lucide-react";
import { Button } from "@/components/ui/button";
import { cn } from "@/lib/utils";
import { site } from "@/lib/site";
import { OPEN_CONSENT_EVENT, parseConsent, saveConsent, useConsentRaw } from "@/lib/consent";
import { CLARITY_ID, GA_ID, analyticsConfigured, clearAnalyticsCookies, track } from "@/lib/analytics";
import { captureAttribution } from "@/lib/attribution";

/**
 * Cookie banner + preferences, consent-gated analytics scripts and CTA click
 * tracking. Mounted once in the root layout.
 */
export function ConsentManager() {
  const raw = useConsentRaw();
  const consent = raw === null ? null : parseConsent(raw);
  const [reopened, setReopened] = useState(false);
  const [view, setView] = useState<"summary" | "prefs">("summary");
  const [draft, setDraft] = useState(false);
  const prevAnalytics = useRef<boolean | null>(null);

  const visible = raw !== null && (consent === null || reopened);
  const analyticsOn = consent?.analytics === true;

  // Reopen from the footer link (or anywhere that dispatches the event).
  useEffect(() => {
    const open = () => {
      setDraft(hasAnalytics());
      setView("prefs");
      setReopened(true);
    };
    window.addEventListener(OPEN_CONSENT_EVENT, open);
    return () => window.removeEventListener(OPEN_CONSENT_EVENT, open);
  }, []);

  // Withdrawn consent: drop analytics cookies and reload so loaded scripts go away.
  useEffect(() => {
    if (raw === null) return;
    if (prevAnalytics.current === true && !analyticsOn) {
      clearAnalyticsCookies();
      window.location.reload();
    }
    prevAnalytics.current = analyticsOn;
  }, [raw, analyticsOn]);

  useEffect(() => captureAttribution(), []);

  // cta_click: delegated, so server-rendered CTAs need no client code.
  useEffect(() => {
    if (!analyticsOn || !analyticsConfigured) return;
    const onClick = (e: MouseEvent) => {
      const a = (e.target as Element | null)?.closest?.("a[href]") as HTMLAnchorElement | null;
      if (!a) return;
      const cta = ctaFor(a);
      if (cta) track("cta_click", cta);
    };
    document.addEventListener("click", onClick, { capture: true });
    return () => document.removeEventListener("click", onClick, { capture: true });
  }, [analyticsOn]);

  function decide(analytics: boolean) {
    saveConsent(analytics);
    setReopened(false);
    setView("summary");
  }

  return (
    <>
      {analyticsOn && GA_ID && (
        <>
          <Script src={`https://www.googletagmanager.com/gtag/js?id=${encodeURIComponent(GA_ID)}`} strategy="afterInteractive" />
          <Script id="ga4-init" strategy="afterInteractive">
            {`window.dataLayer=window.dataLayer||[];function gtag(){dataLayer.push(arguments);}window.gtag=gtag;gtag('js',new Date());gtag('config',${JSON.stringify(GA_ID)},{anonymize_ip:true});`}
          </Script>
        </>
      )}
      {analyticsOn && CLARITY_ID && (
        <Script id="clarity-init" strategy="afterInteractive">
          {`(function(c,l,a,r,i,t,y){c[a]=c[a]||function(){(c[a].q=c[a].q||[]).push(arguments)};t=l.createElement(r);t.async=1;t.src="https://www.clarity.ms/tag/"+i;y=l.getElementsByTagName(r)[0];y.parentNode.insertBefore(t,y);})(window,document,"clarity","script",${JSON.stringify(CLARITY_ID)});window.clarity("consent");`}
        </Script>
      )}

      <AnimatePresence>
        {visible && (
          <ConsentPanel
            key="consent"
            view={view}
            draft={draft}
            canDismiss={consent !== null}
            onDraft={setDraft}
            onView={(v) => {
              if (v === "prefs") setDraft(consent?.analytics ?? false);
              setView(v);
            }}
            onDecide={decide}
            onDismiss={() => {
              setReopened(false);
              setView("summary");
            }}
          />
        )}
      </AnimatePresence>
    </>
  );
}

function hasAnalytics() {
  const match = document.cookie.split("; ").find((c) => c.startsWith("oc_consent="));
  return parseConsent(match ? match.slice("oc_consent=".length) : "")?.analytics === true;
}

const CTA_PATHS = new Set(["/book-a-demo", "/book-demo", "/contact-sales", "/pricing"]);

function ctaFor(a: HTMLAnchorElement): { label: string; href: string; location: string } | null {
  let url: URL;
  try {
    url = new URL(a.href, window.location.href);
  } catch {
    return null;
  }
  const toApp = a.href.startsWith(site.app.signup) || a.href.startsWith(site.app.login);
  const toLeadPage = url.origin === window.location.origin && CTA_PATHS.has(url.pathname);
  if (!a.dataset.cta && !toApp && !toLeadPage) return null;

  const label = (a.dataset.cta || a.getAttribute("aria-label") || a.textContent || "").trim().replace(/\s+/g, " ").slice(0, 80);
  const region = a.closest("header") ? "header" : a.closest("footer") ? "footer" : a.closest("section[id]")?.id || "body";
  const location = a.dataset.ctaLocation || url.searchParams.get("ref") || `${window.location.pathname}#${region}`;
  return { label, href: url.origin === window.location.origin ? url.pathname : `${url.origin}${url.pathname}`, location };
}

type PanelProps = {
  view: "summary" | "prefs";
  draft: boolean;
  canDismiss: boolean;
  onDraft: (v: boolean) => void;
  onView: (v: "summary" | "prefs") => void;
  onDecide: (analytics: boolean) => void;
  onDismiss: () => void;
};

function ConsentPanel({ view, draft, canDismiss, onDraft, onView, onDecide, onDismiss }: PanelProps) {
  const titleId = useId();
  const descId = useId();
  const ref = useRef<HTMLDivElement>(null);

  useEffect(() => {
    if (canDismiss) ref.current?.focus();
  }, [canDismiss]);

  useEffect(() => {
    if (!canDismiss) return;
    const onKey = (e: KeyboardEvent) => e.key === "Escape" && onDismiss();
    window.addEventListener("keydown", onKey);
    return () => window.removeEventListener("keydown", onKey);
  }, [canDismiss, onDismiss]);

  return (
    <motion.div
      ref={ref}
      tabIndex={-1}
      role="dialog"
      aria-modal="false"
      aria-labelledby={titleId}
      aria-describedby={descId}
      initial={{ opacity: 0, y: 24 }}
      animate={{ opacity: 1, y: 0 }}
      exit={{ opacity: 0, y: 24 }}
      transition={{ duration: 0.35, ease: [0.22, 1, 0.36, 1] }}
      className="bubble fixed inset-x-3 bottom-3 z-[60] max-h-[calc(100dvh-1.5rem)] overflow-y-auto border border-line bg-white p-5 text-ink shadow-[0_28px_70px_-24px_rgb(5_43_38/0.55)] outline-none sm:inset-x-auto sm:bottom-5 sm:left-5 sm:w-[27rem] sm:p-6"
    >
      <div className="flex items-start gap-3">
        <span aria-hidden className="mt-0.5 inline-flex size-9 shrink-0 items-center justify-center rounded-full bg-brand-50 text-brand-600">
          <Cookie className="size-4.5" />
        </span>
        <div className="min-w-0 flex-1">
          <h2 id={titleId} className="font-display text-lg font-semibold">
            {view === "prefs" ? "Cookie preferences" : "Cookies, your call"}
          </h2>
          <p id={descId} className="mt-1 text-sm leading-relaxed text-muted">
            {view === "prefs"
              ? "Choose what this site may use. You can change this any time from the footer."
              : "We use necessary cookies to run this site. With your OK, we'd also use analytics to learn which pages help people most."}{" "}
            <Link href="/legal/cookies" className="font-semibold text-ink underline underline-offset-4 hover:text-brand-600">
              Cookie policy
            </Link>
          </p>
        </div>
        {canDismiss && (
          <button type="button" onClick={onDismiss} aria-label="Close cookie preferences" className="-mt-1 -mr-2 inline-flex size-10 shrink-0 items-center justify-center rounded-full text-muted hover:bg-ink/5 hover:text-ink">
            <X className="size-4.5" />
          </button>
        )}
      </div>

      {view === "prefs" && (
        <ul className="mt-4 space-y-2">
          <PrefRow title="Necessary" body="Security, form protection and remembering this choice." checked locked />
          <PrefRow
            title="Analytics"
            body={
              analyticsConfigured
                ? `${[GA_ID && "Google Analytics", CLARITY_ID && "Microsoft Clarity"].filter(Boolean).join(" and ")} to measure visits and improve pages.`
                : "Measure visits and improve pages. No analytics tools are active on this site right now."
            }
            checked={draft}
            onChange={onDraft}
          />
        </ul>
      )}

      <div className="mt-5 grid grid-cols-2 gap-2">
        <Button variant="outline" onClick={() => onDecide(false)}>
          Reject all
        </Button>
        <Button onClick={() => onDecide(true)}>Accept all</Button>
        {view === "prefs" ? (
          <Button variant="ghost" className="col-span-2 border border-line" onClick={() => onDecide(draft)}>
            Save my choices
          </Button>
        ) : (
          <Button variant="ghost" className="col-span-2 underline-offset-4 hover:underline" onClick={() => onView("prefs")}>
            Preferences
          </Button>
        )}
      </div>
    </motion.div>
  );
}

function PrefRow({ title, body, checked, locked, onChange }: { title: string; body: string; checked: boolean; locked?: boolean; onChange?: (v: boolean) => void }) {
  const id = useId();
  return (
    <li className="flex items-center gap-4 rounded-2xl border border-line bg-paper/60 px-4 py-3">
      <div className="min-w-0 flex-1">
        <p id={id} className="text-sm font-semibold">
          {title}
          {locked && <span className="ml-2 rounded-full bg-brand-50 px-2 py-0.5 text-xs font-semibold text-brand-600">Always on</span>}
        </p>
        <p className="mt-0.5 text-[0.8rem] leading-snug text-muted">{body}</p>
      </div>
      <button
        type="button"
        role="switch"
        aria-checked={checked}
        aria-labelledby={id}
        disabled={locked}
        onClick={() => onChange?.(!checked)}
        className="inline-flex h-10 shrink-0 items-center disabled:cursor-not-allowed disabled:opacity-60"
      >
        <span className={cn("relative h-6 w-11 rounded-full transition-colors", checked ? "bg-brand-500" : "bg-ink/20")}>
          <span className={cn("absolute top-0.5 left-0.5 size-5 rounded-full bg-white shadow transition-transform motion-reduce:transition-none", checked && "translate-x-5")} />
        </span>
      </button>
    </li>
  );
}

/** Footer link that reopens the preferences panel. */
export function CookiePreferencesButton({ className }: { className?: string }) {
  return (
    <button type="button" className={className} onClick={() => window.dispatchEvent(new Event(OPEN_CONSENT_EVENT))}>
      Cookie preferences
    </button>
  );
}
