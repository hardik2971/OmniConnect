import { http } from "@/lib/http"
import type { EmailSettings } from "@/api/email.api"

export type OutsideChannel = "telegram" | "sms" | "messenger" | "instagram" | "email"

/** Email channel settings in `credentials`: servers, ports and user names in full, passwords masked. */
export type EmailCredentialKey =
  | "from_name" | "smtp_host" | "smtp_port" | "smtp_encryption" | "smtp_username" | "smtp_password"
  | "imap_host" | "imap_port" | "imap_encryption" | "imap_username" | "imap_password"

export type SmsProvider = "twilio" | "exotel"

/** Exotel keys (API settings of the Exotel dashboard). subdomain is the region: api.exotel.com or api.in.exotel.com. */
export type ExotelKey = "api_key" | "api_token" | "subdomain"

/** Exotel DLT settings; on PATCH an empty value clears one. */
export type ExotelSetting = "dlt_entity_id" | "dlt_template_id" | "sender_id"

export interface ChannelConnection {
  id: string
  type: OutsideChannel
  type_label: string
  name: string
  external_id: string
  details: {
    link?: string; username?: string; page_name?: string; phone_number?: string; email?: string; smtp_host?: string; imap_host?: string
    /** SMS: who sends it. Missing on numbers saved before Exotel was added (those are Twilio). */
    provider?: SmsProvider
    /** Exotel (India, DLT): entity ID, default template ID and sender ID (header). */
    dlt_entity_id?: string; dlt_template_id?: string; sender_id?: string
  }
  last_error: string | null
  last_inbound_at: string | null
  created_at: string
  /** Off: messages still arrive, but nothing is sent and no automation answers. */
  is_enabled: boolean
  /** Saved keys, masked (last four characters only). */
  credentials: Partial<Record<"bot_token" | "account_sid" | "auth_token" | ExotelKey | EmailCredentialKey, string | null>>
  /**
   * Telegram and SMS: where the service sends messages. Null for Messenger and Instagram. Twilio and Telegram are told
   * it for you; an Exotel number's address holds a secret token and is pasted into the Exotel dashboard.
   */
  webhook_url: string | null
  /** Email: when the mailbox was last read (it is read every two minutes). */
  last_checked_at?: string | null
}

export interface WhatsappChannel {
  connected: boolean
  phone_number: string | null
  is_enabled: boolean
}

/** GET /channels */
export interface ChannelsOverview {
  /** is_enabled false: switched off, like a connection (messages arrive, nothing is sent, no automation answers). */
  whatsapp: WhatsappChannel
  website: { active_widgets: number }
  connections: ChannelConnection[]
  /** False when this server isn't set up for the channel. */
  available: Record<OutsideChannel, boolean>
}

export type ConnectChannelBody = { type: OutsideChannel; name?: string; provider?: SmsProvider } & Partial<Record<"bot_token" | "account_sid" | "auth_token" | "phone_number" | "page_id" | ExotelKey | ExotelSetting, string>> & EmailSettings

/** PATCH /channels/{id}. Key fields replace the saved ones (checked, webhook registered again). */
export type UpdateChannelBody = { name?: string; is_enabled?: boolean } & Partial<Record<"bot_token" | "account_sid" | "auth_token" | ExotelKey | ExotelSetting, string>> & EmailSettings

export const channelsApi = {
  overview: () => http.get<ChannelsOverview>("/channels"),
  connect: (body: ConnectChannelBody) => http.post<ChannelConnection>("/channels", body),
  rename: (id: string, name: string) => http.patch<ChannelConnection>(`/channels/${id}`, { name }),
  update: (id: string, body: UpdateChannelBody) => http.patch<ChannelConnection>(`/channels/${id}`, body),
  remove: (id: string) => http.delete(`/channels/${id}`),
  /** PATCH /channels/whatsapp: the main WhatsApp number on or off (administrators). */
  setWhatsapp: (isEnabled: boolean) => http.patch<WhatsappChannel>("/channels/whatsapp", { is_enabled: isEnabled }),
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
