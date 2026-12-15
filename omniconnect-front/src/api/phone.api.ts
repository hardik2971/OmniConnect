import { http } from "@/lib/http"
import { crud } from "@/api/crud"
import type { AudienceSpec } from "@/api/campaigns.api"
import type { ListParams } from "@/types/api"

export interface PhoneLine {
  id: string
  number: string
  name: string
  voice_bot_id: string | null
  voice_bot_name: string | null
  /** False while nobody picks up: no bot, or the bot is switched off. */
  is_answering: boolean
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
  line: { id: string; number: string; name: string } | null
  contact: { id: string; name: string } | null
  voice_bot: { id: string; name: string } | null
  campaign: { id: string; name: string } | null
  is_test: boolean
  duration_seconds: number | null
  answered_at: string | null
  ended_at: string | null
  created_at: string
  /** Only on a single call. */
  transcript?: { speaker: "caller" | "bot"; text: string; at: string }[]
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
  connect: (body: { account_sid: string; auth_token: string; number: string; name?: string; voice_bot_id?: string | null }) => http.post<PhoneLine>("/phone/lines", body),
  update: (id: string, body: { name?: string; voice_bot_id?: string | null }) => http.patch<PhoneLine>(`/phone/lines/${id}`, body),
  disconnect: (id: string) => http.delete(`/phone/lines/${id}`),
}

export const voiceBotsApi = {
  ...crud<VoiceBot>("/phone/voice-bots"),
  names: () => http.get<{ id: string; name: string; is_active?: boolean }[]>("/phone/voice-bots/names"),
  voices: () => http.get<Voice[]>("/phone/voices"),
}

export const phoneCallsApi = {
  list: (params?: ListParams & { direction?: string; status?: string; voice_bot_id?: string; voice_campaign_id?: string }) => http.list<PhoneCall>("/phone/calls", params),
  get: (id: string) => http.get<PhoneCall>(`/phone/calls/${id}`),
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
