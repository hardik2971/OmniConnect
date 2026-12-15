import { http } from "@/lib/http"

export type OutsideChannel = "telegram" | "sms" | "messenger" | "instagram"

export interface ChannelConnection {
  id: string
  type: OutsideChannel
  type_label: string
  name: string
  external_id: string
  details: { link?: string; username?: string; page_name?: string; phone_number?: string }
  last_error: string | null
  last_inbound_at: string | null
  created_at: string
}

/** GET /channels */
export interface ChannelsOverview {
  whatsapp: { connected: boolean; phone_number: string | null }
  website: { active_widgets: number }
  connections: ChannelConnection[]
  /** False when this server isn't set up for the channel. */
  available: Record<OutsideChannel, boolean>
}

export type ConnectChannelBody = { type: OutsideChannel; name?: string } & Partial<Record<"bot_token" | "account_sid" | "auth_token" | "phone_number" | "page_id", string>>

export const channelsApi = {
  overview: () => http.get<ChannelsOverview>("/channels"),
  connect: (body: ConnectChannelBody) => http.post<ChannelConnection>("/channels", body),
  rename: (id: string, name: string) => http.patch<ChannelConnection>(`/channels/${id}`, { name }),
  remove: (id: string) => http.delete(`/channels/${id}`),
}

export type AccountProvider = "meta" | "google_calendar" | "salesforce" | "zoho"

/** GET /connected-accounts row: accounts signed in to with the provider's own page. */
export interface ConnectedAccount {
  provider: AccountProvider
  label: string
  /** False when this server has no app registered with the provider. */
  configured: boolean
  connected: boolean
  name: string | null
  last_error: string | null
  expires_at: string | null
  connected_at: string | null
  last_synced_at: string | null
  settings: { country_code?: string | null; staff_member_id?: string | null }
  sync: { status?: "idle" | "running" | "failed"; error?: string | null; imported?: number; exported?: number; skipped?: number; failed?: number } | null
}

export interface MetaPage {
  id: string
  name: string
  instagram: { id: string; username: string | null } | null
}

export const accountsApi = {
  list: () => http.get<ConnectedAccount[]>("/connected-accounts"),
  start: (p: AccountProvider) => http.post<{ url: string }>(`/connected-accounts/${p}/start`),
  finish: (p: AccountProvider, body: { code: string; state: string; server?: string }) => http.post<ConnectedAccount>(`/connected-accounts/${p}/finish`, body),
  metaPages: () => http.get<MetaPage[]>("/connected-accounts/meta/pages"),
  settings: (p: AccountProvider, body: ConnectedAccount["settings"]) => http.patch<ConnectedAccount>(`/connected-accounts/${p}`, body),
  sync: (p: "salesforce" | "zoho") => http.post<ConnectedAccount>(`/connected-accounts/${p}/sync`),
  disconnect: (p: AccountProvider) => http.delete(`/connected-accounts/${p}`),
}
