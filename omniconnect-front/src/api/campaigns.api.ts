import { http } from "@/lib/http"
import type { ListParams } from "@/types/api"
import type { Campaign, CampaignLimits, CampaignRecipient, CampaignStats, Contact } from "@/types/models"

export interface CampaignBody {
  name: string
  channel?: "whatsapp"
  campaign_type?: "one_time" | "drip"
  drip_id?: string | null
  audience_type: "all" | "segment" | "contacts" | "tags"
  segment_id?: string | null
  contact_ids?: string[]
  tags?: string[]
  message_template_id: string
  template_language?: string
  template_variables?: Record<string, string>
  header_media_url?: string | null
  schedule_type: "now" | "later"
  scheduled_at?: string | null
  timezone?: string
  auto_retry_enabled?: boolean
}

export const campaignsApi = {
  limits: () => http.get<CampaignLimits>("/campaigns/overview/limits"),
  stats: (params?: { from?: string; to?: string }) => http.get<CampaignStats>("/campaigns/overview/stats", params),
  export: (params?: ListParams) => http.blob("/campaigns/export", params),
  list: (params?: ListParams & { status?: string }) => http.list<Campaign>("/campaigns", params),
  get: (id: string) => http.get<Campaign>(`/campaigns/${id}`),
  recipients: (id: string, params?: ListParams & { status?: string }) =>
    http.list<CampaignRecipient>(`/campaigns/${id}/recipients`, params),
  update: (id: string, body: Partial<CampaignBody>) => http.patch<Campaign>(`/campaigns/${id}`, body),
  create: (body: CampaignBody) => http.post<Campaign>("/campaigns", body),
  audienceCounts: (body: Partial<CampaignBody>) =>
    http.post<{ total: number; valid: number; invalid: number; opted_out?: number }>("/campaigns/audience/counts", body),
  invalidContacts: (body: Partial<CampaignBody>) => http.post<Contact[]>("/campaigns/audience/invalid-contacts", body),
  schedule: (id: string, body: { scheduled_at: string; timezone?: string }) => http.post<Campaign>(`/campaigns/${id}/schedule`, body),
  sendNow: (id: string) => http.post<Campaign>(`/campaigns/${id}/send-now`),
  resendFailed: (id: string) => http.post(`/campaigns/${id}/recipients/resend-failed`),
  resendRecipient: (id: string, contactId: string) => http.post(`/campaigns/${id}/recipients/${contactId}/resend`),
  remove: (id: string) => http.delete(`/campaigns/${id}`),
}

export const campaignSimulationApi = {
  list: () => http.list<{ id: string; status: string; created_at: string }>("/campaign-simulation"),
  run: (id: string) => http.get<Record<string, unknown>>(`/campaign-simulation/runs/${id}`),
  start: (body: Record<string, unknown>) => http.post<{ id: string }>("/campaign-simulation/runs", body),
}
