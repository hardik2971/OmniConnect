import type { AdAudienceRef, AdCampaignBody, AdDraft, AdDraftData, AdDraftPlan, AdGoal, AdInterest, AdLocation, AdPlacement, AdTargeting } from "@/api/ads.api"
import { uploadsApi } from "@/api/inbox.api"

/** A picture or video already stored here. */
export interface Media {
  id: string
  url: string | null
  file_name: string | null
  media_type: string
}

export interface AdForm {
  key: string
  name: string
  media: Media | null
  /** Chosen but not uploaded yet. */
  file: File | null
  cover: Media | null
  coverFile: File | null
  text: string
  headline: string
  description: string
  cta: string
  link: string
  url_tags: string
}

export interface SetForm {
  key: string
  name: string
  countries: string[]
  age_min: string
  age_max: string
  gender: "all" | "men" | "women"
  budget: string
  interests: AdInterest[]
  locations: AdLocation[]
  /** Its own targeting replaces countries, places, ages, gender and interests. */
  saved_audience_id: string
  audiences: AdAudienceRef[]
  excluded_audiences: AdAudienceRef[]
  placements: { mode: "automatic" | "manual"; positions: AdPlacement[] }
  ads: AdForm[]
}

export interface Plan {
  account_id: string
  page_id: string
  name: string
  objective: AdGoal
  special: string
  budget: { level: "campaign" | "ad_set"; type: "daily" | "lifetime"; amount: string; bid_strategy: "lowest_cost" | "cost_cap"; bid_amount: string }
  starts_at: string
  ends_at: string
  pixel_id: string
  conversion_event: string
  lead_form_id: string
  sets: SetForm[]
}

export type Step = "goal" | "budget" | "audience" | "ads" | "review"

export const STEPS: { value: Step; label: string }[] = [
  { value: "goal", label: "Goal" },
  { value: "budget", label: "Budget" },
  { value: "audience", label: "Ad sets" },
  { value: "ads", label: "Ads" },
  { value: "review", label: "Review" },
]

/** Our words for each goal, the buttons it allows (the server checks the same list) and whether ads need a web address. */
export const GOALS: Record<AdGoal, { label: string; description: string; ctas: string[]; link: "none" | "required" | "optional" }> = {
  whatsapp: { label: "Chats on WhatsApp", description: "A button that opens a WhatsApp chat with you.", ctas: ["WHATSAPP_MESSAGE"], link: "none" },
  messenger: { label: "Chats on Messenger", description: "A button that opens a Messenger chat with your Page.", ctas: ["MESSAGE_PAGE"], link: "none" },
  instagram: { label: "Instagram messages", description: "A button that opens an Instagram chat with your account.", ctas: ["INSTAGRAM_MESSAGE"], link: "none" },
  traffic: { label: "Website visits", description: "People who tap go to your website or shop.", ctas: ["LEARN_MORE", "SHOP_NOW", "SIGN_UP", "BOOK_NOW", "CONTACT_US", "GET_OFFER", "ORDER_NOW", "SUBSCRIBE", "DOWNLOAD"], link: "required" },
  leads: { label: "Leads with a form", description: "People leave their details in a form without leaving Facebook or Instagram.", ctas: ["SIGN_UP", "APPLY_NOW", "GET_QUOTE", "LEARN_MORE", "SUBSCRIBE", "DOWNLOAD"], link: "none" },
  sales: { label: "Sales on your website", description: "Meta shows the ad to people likely to buy, measured by your pixel.", ctas: ["SHOP_NOW", "BUY_NOW", "ORDER_NOW", "GET_OFFER", "LEARN_MORE", "SIGN_UP", "BOOK_NOW"], link: "required" },
  awareness: { label: "Reach", description: "Shown to as many people as possible in the audience.", ctas: ["LEARN_MORE", "SHOP_NOW", "CONTACT_US", "SIGN_UP", "BOOK_NOW"], link: "optional" },
}

/** Hand-picked placements, in Meta's order. */
export const PLACEMENTS: { value: AdPlacement; label: string }[] = [
  { value: "facebook_feed", label: "Facebook feed" },
  { value: "facebook_story", label: "Facebook Stories" },
  { value: "facebook_reels", label: "Facebook Reels" },
  { value: "instagram_feed", label: "Instagram feed" },
  { value: "instagram_story", label: "Instagram Stories" },
  { value: "instagram_reels", label: "Instagram Reels" },
  { value: "whatsapp_status", label: "WhatsApp Status" },
]

const ALL_PLACEMENTS = PLACEMENTS.map((x) => x.value)
const FB_IG = ALL_PLACEMENTS.filter((x) => x !== "whatsapp_status")

/** The placements each goal can choose by hand (the server checks the same list, GET /ads/placements). */
export const GOAL_PLACEMENTS: Record<AdGoal, AdPlacement[]> = {
  whatsapp: ALL_PLACEMENTS,
  messenger: FB_IG,
  instagram: ["instagram_feed", "instagram_story", "instagram_reels"],
  traffic: ALL_PLACEMENTS,
  leads: ALL_PLACEMENTS,
  sales: ALL_PLACEMENTS,
  awareness: ALL_PLACEMENTS,
}

/** WhatsApp Status is never offered with a special ad category. */
export const placementsFor = (goal: AdGoal, special: string) => GOAL_PLACEMENTS[goal].filter((x) => x !== "whatsapp_status" || !special || special === "NONE")

/** Why hand-picked placements can't be used, or undefined. Mirrors the server. */
export function placementProblem(goal: AdGoal, special: string, positions: AdPlacement[]): string | undefined {
  if (!positions.length) return "Choose at least one placement, or let Meta place the ads"
  const allowed = placementsFor(goal, special)
  if (positions.some((x) => !allowed.includes(x))) return "Some of these placements are not available for this goal"
  if (positions.includes("whatsapp_status") && !positions.includes("instagram_story")) return "WhatsApp Status runs only together with Instagram Stories"
  if (positions.includes("facebook_story") && !positions.includes("facebook_feed") && !positions.includes("instagram_story")) return "Facebook Stories need Facebook feed or Instagram Stories as well"
  return undefined
}

export const CTA_LABELS: Record<string, string> = {
  WHATSAPP_MESSAGE: "Send WhatsApp message",
  MESSAGE_PAGE: "Send message",
  INSTAGRAM_MESSAGE: "Send Instagram message",
  LEARN_MORE: "Learn more",
  SHOP_NOW: "Shop now",
  SIGN_UP: "Sign up",
  BOOK_NOW: "Book now",
  CONTACT_US: "Contact us",
  GET_OFFER: "Get offer",
  ORDER_NOW: "Order now",
  SUBSCRIBE: "Subscribe",
  DOWNLOAD: "Download",
  APPLY_NOW: "Apply now",
  GET_QUOTE: "Get quote",
  BUY_NOW: "Buy now",
}

export const CONVERSION_EVENTS = [
  { value: "PURCHASE", label: "Purchase" },
  { value: "ADD_TO_CART", label: "Add to cart" },
  { value: "INITIATED_CHECKOUT", label: "Start checkout" },
  { value: "LEAD", label: "Lead" },
  { value: "COMPLETE_REGISTRATION", label: "Sign-up" },
  { value: "CONTENT_VIEW", label: "Page view" },
]

let counter = 0
const key = () => `k${++counter}`

export const newAd = (): AdForm => ({ key: key(), name: "", media: null, file: null, cover: null, coverFile: null, text: "", headline: "", description: "", cta: "", link: "", url_tags: "" })

export const newSet = (n = 1): SetForm => ({
  key: key(),
  name: n === 1 ? "" : `Ad set ${n}`,
  countries: [],
  age_min: "18",
  age_max: "65",
  gender: "all",
  budget: "",
  interests: [],
  locations: [],
  saved_audience_id: "",
  audiences: [],
  excluded_audiences: [],
  placements: { mode: "automatic", positions: [] },
  ads: [newAd()],
})

/** Who sees the ads of a set beyond countries, age and gender, and where, as the server takes it. */
export function targetingOf(s: SetForm): AdTargeting {
  return {
    interests: s.interests.length ? s.interests.map((i) => ({ id: i.id, name: i.name })) : undefined,
    locations: s.locations.length ? s.locations.map((l) => ({ key: l.key, name: l.name, type: l.type, country_code: l.country_code ?? null, radius: l.type === "city" ? (l.radius ?? null) : null })) : undefined,
    saved_audience_id: s.saved_audience_id || undefined,
    audiences: s.audiences.length ? s.audiences.map((a) => ({ id: a.id, name: a.name })) : undefined,
    excluded_audiences: s.excluded_audiences.length ? s.excluded_audiences.map((a) => ({ id: a.id, name: a.name })) : undefined,
    placements: s.placements.mode === "manual" ? s.placements : undefined,
  }
}

/** Whether the set says where its people are: countries, places, or a saved audience. */
export const hasWhere = (s: SetForm) => s.countries.length > 0 || s.locations.length > 0 || !!s.saved_audience_id

export const emptyPlan = (): Plan => ({
  account_id: "",
  page_id: "",
  name: "",
  objective: "whatsapp",
  special: "",
  budget: { level: "ad_set", type: "daily", amount: "", bid_strategy: "lowest_cost", bid_amount: "" },
  starts_at: "",
  ends_at: "",
  pixel_id: "",
  conversion_event: "PURCHASE",
  lead_form_id: "",
  sets: [newSet()],
})

export const copySet = (s: SetForm): SetForm => ({ ...s, key: key(), name: s.name ? `${s.name} (copy)` : "", ads: s.ads.map((a) => ({ ...a, key: key() })) })

const str = (v: unknown) => (typeof v === "string" ? v : "")

/** The plan a saved draft left, for either kind of draft. */
export function fromDraft(d: AdDraft): Plan {
  const p = emptyPlan()
  const file = (id?: string | null): Media | null => (id && d.files?.[id] ? d.files[id] : null)
  if ((d.data as AdDraftPlan).version !== 2) {
    // The first form: one ad set with one picture ad.
    const x = d.data as AdDraftData
    return {
      ...p,
      name: d.name ?? "",
      account_id: str(x.account_id),
      page_id: str(x.page_id),
      special: str(x.special),
      ends_at: str(x.ends_at),
      sets: [
        {
          ...newSet(),
          countries: x.countries ?? [],
          age_min: x.age_min || "18",
          age_max: x.age_max || "65",
          gender: x.gender ?? "all",
          budget: str(x.daily_budget),
          ads: [{ ...newAd(), headline: str(x.headline), text: str(x.text), media: d.media ? { ...d.media, media_type: "image" } : null }],
        },
      ],
    }
  }
  const x = d.data as AdDraftPlan
  return {
    ...p,
    name: d.name ?? "",
    objective: x.objective ?? "whatsapp",
    account_id: str(x.account_id),
    page_id: str(x.page_id),
    special: str(x.special),
    budget: { ...p.budget, ...(Object.fromEntries(Object.entries(x.budget ?? {}).filter(([, v]) => typeof v === "string")) as Partial<Plan["budget"]>) },
    starts_at: str(x.starts_at),
    ends_at: str(x.ends_at),
    pixel_id: str(x.pixel_id),
    conversion_event: x.conversion_event || "PURCHASE",
    lead_form_id: str(x.lead_form_id),
    sets: (x.ad_sets?.length ? x.ad_sets : [{}]).map((s) => ({
      ...newSet(),
      name: str(s.name),
      countries: s.countries ?? [],
      age_min: s.age_min || "18",
      age_max: s.age_max || "65",
      gender: s.gender ?? "all",
      budget: str(s.budget),
      interests: s.interests ?? [],
      locations: (s.locations ?? []).map((l) => ({ ...l, radius: l.radius == null || l.radius === ("" as unknown) ? null : Number(l.radius) })),
      saved_audience_id: str(s.saved_audience_id),
      audiences: s.audiences ?? [],
      excluded_audiences: s.excluded_audiences ?? [],
      placements: s.placements?.mode === "manual" ? { mode: "manual", positions: s.placements.positions ?? [] } : { mode: "automatic", positions: [] },
      ads: (s.ads?.length ? s.ads : [{}]).map((a) => ({
        ...newAd(),
        name: str(a.name),
        text: str(a.text),
        headline: str(a.headline),
        description: str(a.description),
        cta: str(a.cta),
        link: str(a.link),
        url_tags: str(a.url_tags),
        media: file(a.media_id),
        cover: file(a.cover_media_id),
      })),
    })),
  }
}

/** What a draft keeps. Files must be uploaded first. */
export function toDraft(p: Plan): AdDraftPlan {
  return {
    version: 2,
    objective: p.objective,
    account_id: p.account_id || undefined,
    page_id: p.page_id || undefined,
    special: p.special || undefined,
    budget: p.budget,
    starts_at: p.starts_at || undefined,
    ends_at: p.ends_at || undefined,
    pixel_id: p.pixel_id || undefined,
    conversion_event: p.conversion_event || undefined,
    lead_form_id: p.lead_form_id || undefined,
    ad_sets: p.sets.map((s) => ({
      name: s.name,
      countries: s.countries,
      age_min: s.age_min,
      age_max: s.age_max,
      gender: s.gender,
      budget: s.budget,
      interests: s.interests,
      locations: s.locations,
      saved_audience_id: s.saved_audience_id || null,
      audiences: s.audiences,
      excluded_audiences: s.excluded_audiences,
      placements: s.placements,
      ads: s.ads.map((a) => ({ name: a.name, media_id: a.media?.id ?? null, cover_media_id: a.cover?.id ?? null, text: a.text, headline: a.headline, description: a.description, cta: a.cta, link: a.link, url_tags: a.url_tags })),
    })),
  }
}

/** The request that creates the campaign. */
export function toBody(p: Plan, draftId: string): AdCampaignBody {
  const goal = GOALS[p.objective]
  const num = (v: string) => Number(v)
  return {
    account_id: p.account_id,
    name: p.name.trim(),
    objective: p.objective,
    page_id: p.page_id,
    special_ad_category: p.special === "NONE" ? null : p.special,
    budget: {
      level: p.budget.level,
      type: p.budget.type,
      amount: p.budget.level === "campaign" ? num(p.budget.amount) : undefined,
      bid_strategy: p.budget.bid_strategy,
      bid_amount: p.budget.bid_strategy === "cost_cap" ? num(p.budget.bid_amount) : undefined,
    },
    starts_at: p.starts_at ? new Date(p.starts_at).toISOString() : null,
    ends_at: p.ends_at ? new Date(p.ends_at).toISOString() : null,
    pixel_id: p.objective === "sales" ? p.pixel_id : undefined,
    conversion_event: p.objective === "sales" ? p.conversion_event : undefined,
    lead_form_id: p.objective === "leads" ? p.lead_form_id : undefined,
    draft_id: draftId || undefined,
    ad_sets: p.sets.map((s) => ({
      name: s.name.trim(),
      countries: s.countries,
      age_min: num(s.age_min),
      age_max: num(s.age_max),
      gender: s.gender,
      budget: p.budget.level === "ad_set" ? num(s.budget) : undefined,
      ...targetingOf(s),
      // Placements the goal no longer allows (it changed after they were picked) are not sent.
      placements: s.placements.mode === "manual" ? { mode: "manual", positions: s.placements.positions.filter((x) => placementsFor(p.objective, p.special).includes(x)) } : undefined,
      ads: s.ads.map((a) => ({
        name: a.name.trim() || undefined,
        media_id: a.media!.id,
        cover_media_id: a.media?.media_type === "video" ? (a.cover?.id ?? null) : null,
        text: a.text.trim(),
        headline: a.headline.trim(),
        description: a.description.trim() || undefined,
        cta: goal.ctas.includes(a.cta) ? a.cta : goal.ctas[0],
        link: goal.link === "none" ? undefined : a.link.trim() || undefined,
        url_tags: goal.link === "none" ? undefined : a.url_tags.trim() || undefined,
      })),
    })),
  }
}

/** Uploads every chosen file once, and gives the plan back with stored files. */
export async function withUploads(p: Plan): Promise<Plan> {
  const up = async (f: File): Promise<Media> => {
    const u = await uploadsApi.upload(f, "ads")
    return { id: u.id!, url: u.url, file_name: f.name, media_type: f.type.startsWith("video/") ? "video" : "image" }
  }
  const sets: SetForm[] = []
  for (const s of p.sets) {
    const ads: AdForm[] = []
    for (const a of s.ads) {
      ads.push({ ...a, media: a.file ? await up(a.file) : a.media, file: null, cover: a.coverFile ? await up(a.coverFile) : a.cover, coverFile: null })
    }
    sets.push({ ...s, ads })
  }
  return { ...p, sets }
}

/** What still needs an answer, keyed like the server's errors. */
export function problems(p: Plan, hasPage: boolean): Record<string, string> {
  const e: Record<string, string> = {}
  const goal = GOALS[p.objective]
  const money = (v: string) => Number(v) >= 0.5
  if (!p.name.trim()) e.name = "Give it a name"
  if (!hasPage) e.page_id = "Choose a Page"
  if (!p.special) e.special_ad_category = "Meta needs an answer to this"
  if (p.objective === "sales" && !p.pixel_id) e.pixel_id = "Choose a pixel"
  if (p.objective === "leads" && !p.lead_form_id) e.lead_form_id = "Choose a form"
  if (p.budget.level === "campaign" && !money(p.budget.amount)) e["budget.amount"] = "Enter an amount"
  if (p.budget.bid_strategy === "cost_cap" && !(Number(p.budget.bid_amount) > 0)) e["budget.bid_amount"] = "Enter the cost to aim for"
  if (p.budget.type === "lifetime" && !p.ends_at) e.ends_at = "A total budget needs an end date"
  if (p.ends_at && p.starts_at && new Date(p.ends_at) <= new Date(p.starts_at)) e.ends_at = "The end must be after the start"
  p.sets.forEach((s, i) => {
    if (!s.name.trim()) e[`ad_sets.${i}.name`] = "Give it a name"
    if (!hasWhere(s)) e[`ad_sets.${i}.countries`] = "Choose at least one country or place"
    const allowed = placementsFor(p.objective, p.special)
    const placement = s.placements.mode === "manual" ? placementProblem(p.objective, p.special, s.placements.positions.filter((x) => allowed.includes(x))) : undefined
    if (placement) e[`ad_sets.${i}.placements`] = placement
    if (Number(s.age_max) < Number(s.age_min)) e[`ad_sets.${i}.age_max`] = "The second age must be higher"
    if (p.budget.level === "ad_set" && !money(s.budget)) e[`ad_sets.${i}.budget`] = "Enter an amount"
    s.ads.forEach((a, j) => {
      const at = `ad_sets.${i}.ads.${j}`
      if (!a.media && !a.file) e[`${at}.media_id`] = "Add a picture or a video"
      if (!a.text.trim()) e[`${at}.text`] = "Write the text of the ad"
      if (!a.headline.trim()) e[`${at}.headline`] = "Write a headline"
      if (goal.link === "required" && !/^https?:\/\/\S+\.\S+/.test(a.link.trim())) e[`${at}.link`] = "Enter the web address, starting with https://"
      if (goal.link === "optional" && a.link.trim() && !/^https?:\/\/\S+\.\S+/.test(a.link.trim())) e[`${at}.link`] = "Enter the web address, starting with https://"
      if (/[\s#]/.test(a.url_tags.trim())) e[`${at}.url_tags`] = "No spaces or # in the tracking tags"
    })
  })
  return e
}

/** The step that shows a field. */
export function stepOf(path: string): Step {
  if (/^ad_sets\.\d+\.ads\./.test(path)) return "ads"
  if (path.startsWith("ad_sets.")) return "audience"
  if (path.startsWith("budget") || path === "ends_at" || path === "starts_at") return "budget"
  if (path === "campaign") return "review"
  return "goal"
}

/** The daily amount one ad set may spend, for the estimate. */
export function dailyFor(p: Plan, s: SetForm): number | undefined {
  const total = p.budget.level === "campaign" ? Number(p.budget.amount) / Math.max(1, p.sets.length) : Number(s.budget)
  if (!(total > 0)) return undefined
  if (p.budget.type === "daily") return total
  if (!p.ends_at) return undefined
  const days = Math.max(1, Math.ceil((new Date(p.ends_at).getTime() - (p.starts_at ? new Date(p.starts_at).getTime() : Date.now())) / 86_400_000))
  return total / days
}

/** Suggested tracking tags for a campaign name. */
export const utmFor = (name: string) => `utm_source=facebook&utm_medium=paid&utm_campaign=${encodeURIComponent(name.trim().toLowerCase().replace(/\s+/g, "-") || "campaign")}`
