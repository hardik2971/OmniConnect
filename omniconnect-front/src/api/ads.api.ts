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
  data: AdDraftData
  media: { id: string; url: string; file_name: string | null } | null
  created_by: string | null
  created_at: string
  updated_at: string
}

export interface AdDraftBody {
  name: string | null
  media_id: string | null
  data: AdDraftData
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
