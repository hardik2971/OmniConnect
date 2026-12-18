import { http } from "@/lib/http"
import type { ListParams, Paginated } from "@/types/api"
import type {
  Campaign,
  CampaignAudienceCounts,
  CampaignAudienceType,
  CampaignChannelOption,
  CampaignLimits,
  CampaignRecipient,
  CampaignStats,
} from "@/types/models"

/** `POST /campaigns` body — mirrors `CampaignService::createRules()`. */
export interface CampaignBody {
  name: string
  /** "whatsapp" or a channel type; `channel_connection_id` picks the connection (its type wins). */
  channel?: string
  /** Send on this channel connection instead of WhatsApp (the written message, no template). */
  channel_connection_id?: string | null
  /** Channels to try next, in order: "whatsapp" or channel connection ids. */
  fallback_channels?: string[] | null
  /** WhatsApp first: move on when the message isn't delivered within this many minutes. Null: only when it fails. */
  fallback_after_minutes?: number | null
  /** A picture or file (`/uploads` id) sent with the written message where the channel allows it. */
  media_upload_id?: string | null
  campaign_type?: "single_send" | "drip"
  drip_id?: string | null
  audience_type: CampaignAudienceType
  segment_id?: string | null
  contact_ids?: string[]
  tag_ids?: string[]
  reach_method?: "template" | "session_message"
  message_template_id?: string | null
  template_language?: string
  /** `{ body: [...], header: [...] | "<media url>", buttons: [...], cards: [{ body, header, buttons }] }`; values may use `{{contact.name}}` etc. */
  template_variables?: Record<string, unknown>
  /** `session_message` only: `{Hi|Hello}` picks a wording per person, `{{contact.name}}` etc. are filled in. */
  message_body?: string | null
  schedule_type?: "now" | "later" | null
  scheduled_at?: string | null
  timezone?: string
  auto_retry_enabled?: boolean
  /** On an email channel: the subject (contact fields like `{{contact.first_name}}` work). Needed unless an email template gives one. */
  email_subject?: string | null
  /** One-time campaigns on an email channel: an email template that gives the mail its look. */
  email_template_id?: string | null
}

export type AudienceSpec = Pick<CampaignBody, "audience_type" | "segment_id" | "contact_ids" | "tag_ids">

/** Audience counts per channel: the campaign's channels and how it reaches people. */
export type ReachSpec = AudienceSpec & Pick<CampaignBody, "channel_connection_id" | "fallback_channels" | "reach_method" | "message_template_id" | "campaign_type">

interface RecipientsResponse {
  counts: { sent: number; not_sent: number; total: number }
  group: "sent" | "not_sent"
  page: number
  per_page: number
  total: number
  total_pages: number
  recipients: CampaignRecipient[]
}

export const campaignsApi = {
  limits: () => http.get<CampaignLimits>("/campaigns/overview/limits"),
  stats: (params?: { from?: string; to?: string }) => http.get<CampaignStats>("/campaigns/overview/stats", params),
  export: (params?: ListParams) => http.blob("/campaigns/export", params),
  list: (params?: ListParams & { status?: string }) => http.list<Campaign>("/campaigns", params),
  get: (id: string) => http.get<Campaign>(`/campaigns/${id}`),
  /** Recipients come back grouped (`sent` | `not_sent`) with their own pagination block. */
  recipients: async (
    id: string,
    params?: ListParams & { group?: "sent" | "not_sent" },
  ): Promise<Paginated<CampaignRecipient> & { counts: RecipientsResponse["counts"] }> => {
    const r = await http.get<RecipientsResponse>(`/campaigns/${id}/recipients`, params)
    return {
      items: Array.isArray(r?.recipients) ? r.recipients : [],
      counts: r?.counts ?? { sent: 0, not_sent: 0, total: 0 },
      pagination: { page: r?.page ?? 1, per_page: r?.per_page ?? 20, total: r?.total ?? 0, total_pages: r?.total_pages ?? 1 },
    }
  },
  update: (id: string, body: Partial<CampaignBody>) => http.patch<Campaign>(`/campaigns/${id}`, body),
  create: (body: CampaignBody) => http.post<Campaign>("/campaigns", body),
  channels: () => http.get<CampaignChannelOption[]>("/campaigns/channels"),
  audienceCounts: (body: AudienceSpec | ReachSpec) => http.post<CampaignAudienceCounts>("/campaigns/audience/counts", body),
  invalidContacts: (body: AudienceSpec) => http.post<{ contact_ids: string[] }>("/campaigns/audience/invalid-contacts", body),
  schedule: (id: string, body: { scheduled_at: string; timezone?: string }) => http.post<Campaign>(`/campaigns/${id}/schedule`, body),
  unschedule: (id: string) => http.post<Campaign>(`/campaigns/${id}/unschedule`),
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

/** Public: the unsubscribe link of campaign mail (`/unsubscribe?token=…`). No session needed. */
export const emailUnsubscribeApi = {
  status: (token: string) => http.get<{ business_name: string; unsubscribed: boolean }>("/email/unsubscribe", { token }),
  unsubscribe: (token: string) => http.post<{ business_name: string; unsubscribed: boolean }>("/email/unsubscribe", { token }),
}
