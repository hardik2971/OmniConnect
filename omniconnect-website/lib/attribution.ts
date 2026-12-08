/**
 * Client-only attribution for lead forms. UTM params from the landing URL are
 * kept in sessionStorage (first touch in the tab) so they survive navigation
 * to /contact-sales or /book-a-demo. Sent with the lead, never to third parties.
 */
const KEY = "oc_utm";
const UTM_KEYS = ["source", "medium", "campaign", "term", "content"] as const;
type Utm = Partial<Record<(typeof UTM_KEYS)[number], string>>;

function fromUrl(search: string): Utm {
  const p = new URLSearchParams(search);
  const out: Utm = {};
  for (const k of UTM_KEYS) {
    const v = p.get(`utm_${k}`);
    if (v) out[k] = v.slice(0, 300);
  }
  return out;
}

/** Call on page load: remembers UTM params when the URL carries them. */
export function captureAttribution() {
  try {
    const utm = fromUrl(window.location.search);
    if (Object.keys(utm).length && !sessionStorage.getItem(KEY)) {
      sessionStorage.setItem(KEY, JSON.stringify({ utm, referrer: document.referrer.slice(0, 300) }));
    }
  } catch {
    /* storage unavailable */
  }
}

export function getAttribution(): { page: string; referrer?: string; utm?: Utm } {
  const page = window.location.pathname;
  let stored: { utm?: Utm; referrer?: string } = {};
  try {
    stored = JSON.parse(sessionStorage.getItem(KEY) ?? "{}");
  } catch {
    /* ignore */
  }
  const current = fromUrl(window.location.search);
  const utm = Object.keys(current).length ? current : stored.utm;
  const referrer = stored.referrer || document.referrer || undefined;
  return { page, referrer: referrer?.slice(0, 300), utm: utm && Object.keys(utm).length ? utm : undefined };
}
