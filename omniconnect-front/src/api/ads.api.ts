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
  analytics: (p: { account_id: string; days: number; fresh?: 1 }) => http.get<AdAnalytics>("/ads/analytics", p),
  create: (form: FormData) => http.upload<{ id: string }>("/ads/campaigns", form),
  /** Campaign, ad set or ad. */
  setOn: (id: string, is_on: boolean) => http.patch<{ id: string; is_on: boolean }>(`/ads/objects/${id}`, { is_on }),
  remove: (id: string) => http.delete(`/ads/campaigns/${id}`),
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
  list: (params?: ListParams & { status?: string }) => http.list<SocialPost>("/social-posts", params),
  places: () => http.get<SocialTarget[]>("/social-posts/places"),
  create: (body: SocialPostBody) => http.post<SocialPost>("/social-posts", body),
  update: (id: string, body: SocialPostBody) => http.patch<SocialPost>(`/social-posts/${id}`, body),
  remove: (id: string) => http.delete(`/social-posts/${id}`),
}
