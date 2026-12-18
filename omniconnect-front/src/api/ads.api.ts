import { http } from "@/lib/http"
import type { ListParams } from "@/types/api"

export interface AdAccount {
  id: string
  external_id: string
  name: string
  business_name: string | null
  currency: string
  timezone: string | null
  is_default: boolean
}

export interface AdFigures {
  spend: number
  conversations: number
  cost_per_conversation: number | null
  impressions: number
  reach: number
  link_clicks: number
  ctr: number
}

interface AdObject {
  id: string
  name: string
  is_on: boolean
  /** Meta's own word for what it is doing: active, paused, in_process, with_issues… */
  status: string
}

export interface AdCampaign extends AdObject {
  objective: string | null
  ad_sets: number
  daily_budget: number | null
  lifetime_budget: number | null
  created_at: string | null
  figures: AdFigures
}

export interface AdSet extends AdObject {
  daily_budget: number | null
  lifetime_budget: number | null
  countries: string[]
  age_min: number | null
  age_max: number | null
  figures: AdFigures
  ads: (AdObject & { thumbnail_url: string | null; title: string | null; body: string | null; figures: AdFigures })[]
}

/** An ad set in the list of the whole account. */
export interface AdSetRow extends AdObject {
  campaign: { id: string; name: string } | null
  daily_budget: number | null
  lifetime_budget: number | null
  figures: AdFigures
}

/** An ad in the list of the whole account. */
export interface AdRow extends AdObject {
  campaign: { id: string; name: string } | null
  ad_set: { id: string; name: string } | null
  thumbnail_url: string | null
  title: string | null
  body: string | null
  figures: AdFigures
}

/** The form of a new ad, as it was left. Every field is optional. */
export interface AdDraftData {
  account_id?: string
  page_id?: string
  daily_budget?: string
  ends_at?: string
  age_min?: string
  age_max?: string
  gender?: "all" | "men" | "women"
  special?: string
  headline?: string
  text?: string
  countries?: string[]
}

export interface AdDraft {
  id: string
  name: string | null
  /** The first form (one ad) has flat fields; a whole campaign has version 2. */
  data: AdDraftData | AdDraftPlan
  media: { id: string; url: string; file_name: string | null } | null
  /** Pictures and videos of a whole-campaign draft, by id. */
  files: Record<string, { id: string; url: string | null; file_name: string | null; media_type: string }>
  objective: AdGoal
  created_by: string | null
  created_at: string
  updated_at: string
}

export interface AdDraftBody {
  name: string | null
  media_id: string | null
  data: AdDraftData | AdDraftPlan
}

export interface AdCampaignDetail extends AdObject {
  account: { id: string; name: string; currency: string }
  objective: string | null
  daily_budget: number | null
  lifetime_budget: number | null
  special_ad_categories: string[]
  created_at: string | null
  ad_sets: AdSet[]
}

export interface AdAnalytics {
  currency: string
  from: string
  to: string
  totals: AdFigures
  by_day: ({ date: string } & AdFigures)[]
  /** From our own inbox: chats an ad started, the people behind them, and how many of those ordered. */
  funnel: { chats: number; people: number; ordered: number }
}

export const adsApi = {
  accounts: () => http.get<AdAccount[]>("/ads/accounts"),
  available: () => http.get<{ external_id: string; name: string; business_name: string | null; currency: string | null; linked: boolean }[]>("/ads/accounts/available"),
  link: (external_id: string) => http.post<AdAccount>("/ads/accounts", { external_id }),
  makeDefault: (id: string) => http.post<AdAccount>(`/ads/accounts/${id}/default`),
  unlink: (id: string) => http.delete(`/ads/accounts/${id}`),
  campaigns: (p: { account_id: string; days: number; fresh?: 1 }) => http.get<{ account: AdAccount; days: number; campaigns: AdCampaign[] }>("/ads/campaigns", p),
  campaign: (id: string, days: number) => http.get<AdCampaignDetail>(`/ads/campaigns/${id}`, { days }),
  adSets: (p: { account_id: string; days: number; fresh?: 1 }) => http.get<{ account: AdAccount; days: number; ad_sets: AdSetRow[] }>("/ads/ad-sets", p),
  ads: (p: { account_id: string; days: number; fresh?: 1 }) => http.get<{ account: AdAccount; days: number; ads: AdRow[] }>("/ads/ads", p),
  analytics: (p: { account_id: string; days: number; fresh?: 1 }) => http.get<AdAnalytics>("/ads/analytics", p),
  create: (form: FormData) => http.upload<{ id: string }>("/ads/campaigns", form),
  /** Campaign, ad set or ad. */
  setOn: (id: string, is_on: boolean) => http.patch<{ id: string; is_on: boolean }>(`/ads/objects/${id}`, { is_on }),
  remove: (id: string) => http.delete(`/ads/campaigns/${id}`),
}

/** Unfinished new ads, kept in this workspace only. */
export const adDraftsApi = {
  list: () => http.list<AdDraft>("/ads/drafts", { per_page: 50 }),
  get: (id: string) => http.get<AdDraft>(`/ads/drafts/${id}`),
  create: (body: AdDraftBody) => http.post<AdDraft>("/ads/drafts", body),
  update: (id: string, body: AdDraftBody) => http.patch<AdDraft>(`/ads/drafts/${id}`, body),
  remove: (id: string) => http.delete(`/ads/drafts/${id}`),
}

/** What a new campaign is for. Each maps to a Meta objective on the server. */
export type AdGoal = "whatsapp" | "messenger" | "instagram" | "traffic" | "leads" | "sales" | "awareness"

export interface AdBudget {
  level: "campaign" | "ad_set"
  type: "daily" | "lifetime"
  /** With level campaign. */
  amount?: number
  bid_strategy: "lowest_cost" | "cost_cap"
  /** With cost_cap: the average cost per result to aim for. */
  bid_amount?: number
}

/** A hand-picked place where ads show. Which ones a goal allows: GET /ads/placements. */
export type AdPlacement = "facebook_feed" | "facebook_story" | "facebook_reels" | "instagram_feed" | "instagram_story" | "instagram_reels" | "whatsapp_status"

export interface AdInterest {
  id: string
  name: string
  audience?: { lower: number; upper: number } | null
  path?: string[]
}

/** A city or region. Cities may have a radius in km (17–80). */
export interface AdLocation {
  key: string
  name: string
  type: "city" | "region"
  country_code?: string | null
  country_name?: string | null
  region?: string | null
  radius?: number | null
}

export interface AdAudienceRef {
  id: string
  name?: string
}

/** Who sees an ad set beyond countries, age and gender, and where the ads show. Kept with drafts too. */
export interface AdTargeting {
  interests?: AdInterest[]
  locations?: AdLocation[]
  /** Its own targeting replaces countries, places, ages, gender and interests. */
  saved_audience_id?: string | null
  audiences?: AdAudienceRef[]
  excluded_audiences?: AdAudienceRef[]
  /** automatic = Advantage+ placements. */
  placements?: { mode: "automatic" | "manual"; positions: AdPlacement[] }
}

export interface AdAudiences {
  saved: { id: string; name: string; size: { lower: number; upper: number } | null }[]
  custom: { id: string; name: string; kind: "custom" | "lookalike"; size: { lower: number; upper: number } | null }[]
}

/** POST /ads/campaigns with ad_sets: a whole campaign, created switched off. */
export interface AdCampaignBody {
  account_id: string
  name: string
  objective: AdGoal
  page_id: string
  special_ad_category: string | null
  budget: AdBudget
  starts_at?: string | null
  ends_at?: string | null
  pixel_id?: string
  conversion_event?: string
  lead_form_id?: string
  draft_id?: string
  ad_sets: (AdTargeting & {
    name: string
    countries: string[]
    age_min: number
    age_max: number
    gender: "all" | "men" | "women"
    /** With budget level ad_set. */
    budget?: number
    ads: { name?: string; media_id: string; cover_media_id?: string | null; text: string; headline: string; description?: string; cta?: string; link?: string; url_tags?: string }[]
  })[]
}

export interface AdEstimate {
  available: boolean
  reason: string | null
  audience?: { lower: number; upper: number } | null
  daily?: { reach: number; impressions: number; results: number } | null
}

export interface LeadForm {
  id: string
  name: string
  status: string
  leads_count: number | null
  created_at: string | null
  /** Its leads come into the leads list here. */
  tracked: boolean
  webhook: boolean
}

export interface LeadFormBody {
  page_id: string
  name: string
  questions: string[]
  privacy_url: string
  privacy_text?: string
  website_url?: string
}

export interface AdPermissions {
  connected: boolean
  /** False when the permissions could not be read. */
  checked: boolean
  goals: Record<AdGoal, { missing: string[] | null }>
}

/** A whole campaign, kept with the ad builder's own answers (strings while being typed). */
export interface AdDraftPlan {
  version: 2
  objective?: AdGoal
  account_id?: string
  page_id?: string
  special?: string
  budget?: { level?: AdBudget["level"]; type?: AdBudget["type"]; amount?: string; bid_strategy?: AdBudget["bid_strategy"]; bid_amount?: string }
  starts_at?: string
  ends_at?: string
  pixel_id?: string
  conversion_event?: string
  lead_form_id?: string
  ad_sets?: (AdTargeting & {
    name?: string
    countries?: string[]
    age_min?: string
    age_max?: string
    gender?: "all" | "men" | "women"
    budget?: string
    ads?: { name?: string; media_id?: string | null; cover_media_id?: string | null; text?: string; headline?: string; description?: string; cta?: string; link?: string; url_tags?: string }[]
  })[]
}

export const adBuilderApi = {
  create: (body: AdCampaignBody) => http.post<{ id: string; ad_sets: { id: string; ads: string[] }[] }>("/ads/campaigns", body),
  estimate: (
    body: AdTargeting & { account_id: string; objective: AdGoal; page_id?: string; pixel_id?: string; conversion_event?: string; special_ad_category?: string | null; countries: string[]; age_min: number; age_max: number; gender: string; daily_budget?: number },
  ) =>
    http.post<AdEstimate>("/ads/estimate", body),
  pixels: (account_id: string) => http.get<{ id: string; name: string }[]>("/ads/pixels", { account_id }),
  searchInterests: (q: string) => http.get<AdInterest[]>("/ads/targeting/search", { type: "interest", q }),
  searchLocations: (q: string) => http.get<AdLocation[]>("/ads/targeting/search", { type: "location", q }),
  audiences: (account_id: string) => http.get<AdAudiences>("/ads/audiences", { account_id }),
  permissions: () => http.get<AdPermissions>("/ads/permissions"),
  leadForms: (page_id: string) => http.get<LeadForm[]>("/ads/lead-forms", { page_id }),
  createLeadForm: (body: LeadFormBody) => http.post<LeadForm>("/ads/lead-forms", body),
  syncLeadForm: (formId: string) => http.post<{ new: number; synced_at: string | null }>(`/ads/lead-forms/${formId}/sync`),
}

export interface SocialTarget {
  type: "facebook" | "instagram"
  page_id: string
  name: string
}

export interface SocialPost {
  id: string
  text: string | null
  status: "draft" | "scheduled" | "publishing" | "published" | "partly" | "failed"
  media: { id: string; url: string; media_type: string; file_name: string | null } | null
  targets: (SocialTarget & { status: "waiting" | "published" | "failed"; error: string | null; url: string | null })[]
  scheduled_at: string | null
  published_at: string | null
  created_by: string | null
  created_at: string
}

export interface SocialPostBody {
  text: string | null
  media_id: string | null
  send: "draft" | "schedule" | "now"
  scheduled_at?: string | null
  targets: SocialTarget[]
}

export const socialPostsApi = {
  list: (params?: ListParams & { status?: string; channel?: string }) => http.list<SocialPost>("/social-posts", params),
  /** Posts per status, with the same search and channel. */
  counts: (params?: { search?: string; channel?: string }) => http.get<Record<SocialPost["status"] | "all", number>>("/social-posts/counts", params),
  places: () => http.get<SocialTarget[]>("/social-posts/places"),
  create: (body: SocialPostBody) => http.post<SocialPost>("/social-posts", body),
  update: (id: string, body: SocialPostBody) => http.patch<SocialPost>(`/social-posts/${id}`, body),
  remove: (id: string) => http.delete(`/social-posts/${id}`),
}
