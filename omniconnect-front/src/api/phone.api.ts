import { http } from "@/lib/http"
import { crud } from "@/api/crud"
import type { AudienceSpec } from "@/api/campaigns.api"
import type { ListParams } from "@/types/api"

export type PhoneProvider = "twilio" | "exotel"

/** Who an Exotel number rings for incoming calls. */
export interface ExotelRingSettings {
  forward_numbers: string[]
  /** Teammates rung on the phone number in their own profile. */
  forward_user_ids: string[]
  /** Outside the workspace's working hours nobody is rung. */
  business_hours_only: boolean
}

export interface PhoneLine {
  id: string
  number: string
  name: string
  /** Exotel numbers ring the team's phones; voice bots, voice flows and voice campaigns need Twilio. */
  provider: PhoneProvider
  /** Exotel numbers only. */
  settings?: ExotelRingSettings
  /** Exotel numbers, administrators only: the addresses to paste in the Exotel App Bazaar flow. */
  exotel?: { account_sid: string; subdomain: string; passthru_url: string; connect_url: string }
  voice_bot_id: string | null
  voice_bot_name: string | null
  /** A voice flow answering the number instead of a voice bot. */
  bot_flow_id: string | null
  bot_flow_name: string | null
  /** False while nobody picks up: no bot or flow, or it is switched off. */
  is_answering: boolean
  /** Calls on this number are recorded at Twilio. */
  record_calls: boolean
  created_at: string
}

export interface Voice {
  id: string
  name: string
  language: string
  language_name: string
  sound: "female" | "male"
}

export interface VoiceBot {
  id: string
  name: string
  voice: string
  voice_name: string
  language: string
  language_name: string
  greeting: string
  instructions: string
  ai_chatbot_id: string | null
  ai_chatbot_name: string | null
  transfer_number: string | null
  max_minutes: number
  /** 0 = always the same wording, 1 = most varied. */
  temperature: number
  is_active: boolean
  numbers: string[]
  calls_count: number
  created_at: string
}

export type PhoneCallStatus = "calling" | "in_progress" | "completed" | "voicemail" | "no_answer" | "busy" | "failed"

export interface PhoneCall {
  id: string
  direction: "inbound" | "outbound"
  status: PhoneCallStatus
  end_reason: string | null
  error: string | null
  number: string
  line: { id: string; number: string; name: string; provider: PhoneProvider } | null
  provider: PhoneProvider
  /** Exotel click-to-call: the teammate whose phone rang first. */
  agent: { id: string; name: string } | null
  contact: { id: string; name: string } | null
  voice_bot: { id: string; name: string } | null
  campaign: { id: string; name: string } | null
  /** The voice flow that answered the call. */
  flow: { id: string; name: string } | null
  /** A voicemail left in a voice flow. */
  voicemail: { status: "recording" | "completed" | "absent" | "failed" | "deleted"; seconds: number | null } | null
  is_test: boolean
  /** Null when the call isn't recorded. `completed` can be played; `recording` while the call goes on. */
  recording: { status: "recording" | "completed" | "absent" | "failed" | "deleted"; seconds: number | null } | null
  duration_seconds: number | null
  answered_at: string | null
  ended_at: string | null
  created_at: string
  /** Only on a single call. */
  transcript?: { speaker: "caller" | "bot"; text: string; at: string }[]
  /** Only on a single call a voice flow answered: the steps it went through, and the keys pressed. */
  path?: { node_id: string; type: string; label: string; input: string | null; result: string | null; at: string | null }[]
  digits?: string
}

/** Call minutes this month; every call is rounded up to the full minute, like Twilio bills it. */
export interface PhoneUsage {
  month: string
  minutes: number
  inbound_minutes: number
  outbound_minutes: number
  calls: number
  /** The plan's call minutes a month; null = unlimited. */
  limit: number | null
  /** Minutes left of the plan's limit this month (never below 0); null = unlimited. */
  remaining: number | null
  lines: { id: string | null; name: string | null; number: string | null; minutes: number; inbound_minutes: number; outbound_minutes: number; calls: number }[]
}

export interface VoiceCampaign {
  id: string
  name: string
  status: "scheduled" | "running" | "paused" | "finished" | "cancelled"
  last_error: string | null
  voice_bot_id: string | null
  voice_bot_name: string | null
  phone_line_id: string | null
  phone_number: string | null
  opening: string
  goal: string | null
  /** Who it calls; resolved again when the campaign starts. */
  audience: AudienceSpec
  voicemail_text: string | null
  calls_per_minute: number
  call_from: string
  call_to: string
  call_days: number[]
  timezone: string
  max_attempts: number
  retry_minutes: number
  people_count: number
  results: Record<"waiting" | "calling" | "answered" | "voicemail" | "no_answer" | "busy" | "failed" | "skipped", number>
  scheduled_at: string | null
  started_at: string | null
  finished_at: string | null
  created_at: string
}

export interface VoiceCampaignPerson {
  id: string
  status: string
  attempts: number
  error: string | null
  next_attempt_at: string | null
  contact: { id: string; name: string; phone: string } | null
}

export type VoiceCampaignBody = AudienceSpec &
  Pick<VoiceCampaign, "name" | "opening" | "goal" | "voicemail_text" | "scheduled_at" | "calls_per_minute" | "max_attempts" | "retry_minutes" | "call_from" | "call_to" | "call_days"> & {
    voice_bot_id: string
    phone_line_id: string
    consent: boolean
  }

export const phoneLinesApi = {
  list: () => http.get<PhoneLine[]>("/phone/lines"),
  connect: (body: { account_sid: string; auth_token: string; number: string; name?: string; voice_bot_id?: string | null; record_calls?: boolean }) => http.post<PhoneLine>("/phone/lines", body),
  /** An ExoPhone with the workspace's own Exotel keys. */
  connectExotel: (body: { api_key: string; api_token: string; account_sid: string; subdomain: string; number: string; name?: string; record_calls?: boolean } & Partial<ExotelRingSettings>) =>
    http.post<PhoneLine>("/phone/lines", { ...body, provider: "exotel" }),
  update: (id: string, body: { name?: string; voice_bot_id?: string | null; bot_flow_id?: string | null; record_calls?: boolean } & Partial<ExotelRingSettings>) => http.patch<PhoneLine>(`/phone/lines/${id}`, body),
  disconnect: (id: string) => http.delete(`/phone/lines/${id}`),
}

export const voiceBotsApi = {
  ...crud<VoiceBot>("/phone/voice-bots"),
  names: () => http.get<{ id: string; name: string; is_active?: boolean }[]>("/phone/voice-bots/names"),
  voices: () => http.get<Voice[]>("/phone/voices"),
}

export type PhoneCallFilters = { direction?: string; status?: string; voice_bot_id?: string; voice_campaign_id?: string }

export const phoneCallsApi = {
  list: (params?: ListParams & PhoneCallFilters) => http.list<PhoneCall>("/phone/calls", params),
  /** CSV of the list with the same filters. */
  export: (params?: PhoneCallFilters & { search?: string }) => http.blob("/phone/calls/export", { ...params }),
  get: (id: string) => http.get<PhoneCall>(`/phone/calls/${id}`),
  /** Calls going on right now in the whole workspace. */
  live: () => http.get<PhoneCall[]>("/phone/calls/live"),
  /** Hangs up a call that is going on. */
  end: (id: string) => http.post<PhoneCall>(`/phone/calls/${id}/end`),
  /** The recording as an MP3, passed on from Twilio by the API. */
  recording: (id: string, download = false) => http.blob(`/phone/calls/${id}/recording`, download ? { download: 1 } : undefined),
  deleteRecording: (id: string) => http.delete(`/phone/calls/${id}/recording`),
  /** The voicemail left in a voice flow, as an MP3. */
  voicemail: (id: string, download = false) => http.blob(`/phone/calls/${id}/voicemail`, download ? { download: 1 } : undefined),
  deleteVoicemail: (id: string) => http.delete(`/phone/calls/${id}/voicemail`),
  usage: () => http.get<PhoneUsage>("/phone/usage"),
  /** Exotel click-to-call: your own phone rings first, then the customer. */
  connect: (body: { phone_line_id: string; contact_id?: string; conversation_id?: string; to?: string }) => http.post<PhoneCall>("/phone/calls/connect", body),
  /** The bot calls this number now. */
  test: (body: { phone_line_id: string; voice_bot_id: string; to: string }) => http.post<PhoneCall>("/phone/calls", body),
}

export const voiceCampaignsApi = {
  list: (params?: ListParams & { status?: string }) => http.list<VoiceCampaign>("/phone/campaigns", params),
  get: (id: string) => http.get<VoiceCampaign>(`/phone/campaigns/${id}`),
  people: (id: string, params?: ListParams & { status?: string }) => http.list<VoiceCampaignPerson>(`/phone/campaigns/${id}/people`, params),
  create: (body: VoiceCampaignBody) => http.post<VoiceCampaign>("/phone/campaigns", body),
  move: (id: string, to: "pause" | "resume" | "cancel") => http.post<VoiceCampaign>(`/phone/campaigns/${id}/${to}`),
  remove: (id: string) => http.delete(`/phone/campaigns/${id}`),
}

/** Numbers that voice bots, voice flows and voice campaigns can use: Exotel can't run them. */
export const twilioLines = (lines: PhoneLine[]) => lines.filter((l) => l.provider !== "exotel")
