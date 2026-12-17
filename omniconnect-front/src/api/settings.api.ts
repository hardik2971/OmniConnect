import { http } from "@/lib/http"
import { crud } from "@/api/crud"
import type { ListParams } from "@/types/api"
import type { Channel } from "@/lib/channels"
import type { BusinessHours, NotificationItem, Team, User, WhatsAppBusinessAccount } from "@/types/models"

export interface UserBody {
  name: string
  email: string
  roles: string[]
  phone?: string | null
  password?: string
  /** PATCH only: disable / re-enable access. */
  is_active?: boolean
  /** Channel keys ("whatsapp", "webchat", channel connection ids) the member is limited to. Null or empty = every channel. */
  channel_access?: string[] | null
}

/** A channel a member can be limited to, or start a chat on. */
export interface ChannelOption {
  key: string
  channel: Channel
  name: string
  connection_id: string | null
  status?: string
  is_enabled?: boolean
}

export const usersApi = {
  ...crud<User, UserBody, Partial<UserBody>>("/users"),
  names: () => http.get<{ id: string; name: string; email?: string; roles?: string[] }[]>("/users/names"),
  /** Administrators: every channel a member can be limited to. */
  channelOptions: () => http.get<ChannelOption[]>("/users/channel-options"),
  resetPassword: (id: string) => http.post(`/users/${id}/reset-password`),
  logoutSessions: (id: string) => http.post(`/users/${id}/logout-sessions`),
  /** Pending invite (status "invited"): issues a new link and e-mails it; returns the updated member. */
  resendInvitation: (id: string) => http.post<User>(`/users/${id}/resend-invitation`),
  transferOwnership: (body: { user_id: string; password?: string }) => http.post("/users/transfer-ownership", body),
  uploadPicture: (file: File) => {
    const form = new FormData()
    form.append("file", file)
    return http.upload<{ url: string }>("/users/profile-picture", form)
  },
  removePicture: () => http.delete("/users/profile-picture"),
  /** The signed-in member's own profile (any role). */
  me: () => http.get<User & { country_code?: string | null }>("/users/me"),
  updateMe: (body: { name?: string; phone?: string | null; country_code?: string | null; language?: string }) =>
    http.patch<User & { country_code?: string | null }>("/users/me", body),
}

export const teamsApi = {
  ...crud<Team>("/teams"),
  names: () => http.get<{ id: string; name: string }[]>("/teams/names"),
  addMembers: (teamId: string, userIds: string[]) => http.post(`/teams/${teamId}/members`, { user_ids: userIds }),
  removeMember: (teamId: string, userId: string) => http.delete(`/teams/${teamId}/members/${userId}`),
}

/** The workspace profile (`/settings/workspace`). */
export interface WorkspaceProfile {
  name: string
  team_size: string | null
  business_category: string | null
  crm_currency: string
  timezone: string
}

export const workspaceApi = {
  get: () => http.get<WorkspaceProfile>("/settings/workspace"),
  update: (body: Partial<WorkspaceProfile>) => http.patch<WorkspaceProfile>("/settings/workspace", body),
}

export const businessHoursApi = {
  get: () => http.get<BusinessHours>("/business-hours"),
  update: (body: BusinessHours) => http.put<BusinessHours>("/business-hours", body),
}

export const wabaApi = {
  get: () => http.get<WhatsAppBusinessAccount | null>("/settings/whatsapp-business-account"),
  channelStatus: () =>
    http.get<{ connected: boolean; status?: string; phone_number?: string; quality_rating?: string; messaging_limit?: string; issues?: string[] }>(
      "/settings/whatsapp-business-account/channel-status",
    ),
  embeddedSignup: (body: { code: string; waba_id?: string; phone_number_id?: string }) =>
    http.post<WhatsAppBusinessAccount>("/settings/whatsapp-business-account/embedded-signup", body),
  connectManual: (body: { waba_id: string; phone_number_id: string; access_token: string }) =>
    http.post<WhatsAppBusinessAccount>("/settings/whatsapp-business-account", body),
  update: (body: Partial<WhatsAppBusinessAccount>) => http.put<WhatsAppBusinessAccount>("/settings/whatsapp-business-account", body),
  syncAppData: () => http.post("/settings/whatsapp-business-account/sync-app-data"),
  syncProfile: () => http.post("/settings/whatsapp-business-account/profile/sync"),
  uploadPicture: (file: File) => {
    const form = new FormData()
    form.append("file", file)
    return http.upload<{ url: string }>("/settings/whatsapp-business-account/profile-picture", form)
  },
  syncPicture: () => http.post("/settings/whatsapp-business-account/profile-picture/sync"),
  removePicture: () => http.delete("/settings/whatsapp-business-account/profile-picture"),
  disconnect: () => http.delete("/settings/whatsapp-business-account"),
}

/**
 * Reply/automation materials. Each kind has its own shape (API: Materials controllers):
 *  - text: {title, content}
 *  - notification: {title, user_ids[]}
 *  - contact attribute: {name, attributes: [{attribute, value}]}
 *  - team assignment: {name, description?, assigned_to (team id)} → returns assigned_team {id,name}
 *  - member assignment: {name, description?, assigned_to (user id)} → returns assigned_user {id,name,email}
 *  - media: {type, title, url, mime_type, file_name, size}
 */
export interface Material {
  id: string
  title?: string
  name?: string
  content?: string
  description?: string | null
  user_ids?: string[]
  attributes?: { attribute: string; value: string }[]
  assigned_to?: string
  assigned_team?: { id: string; name: string } | null
  assigned_user?: { id: string; name: string; email?: string } | null
  type?: string
  url?: string
  mime_type?: string | null
  file_name?: string | null
  size?: number | null
  created_at?: string
}

type Label<K extends string> = { id: string } & Record<K, string>
export const textMaterialsApi = { ...crud<Material>("/text-materials"), titles: () => http.get<Label<"title">[]>("/text-materials/titles") }
export const notificationMaterialsApi = { ...crud<Material>("/notification-materials"), names: () => http.get<Label<"title">[]>("/notification-materials/names") }
export const contactAttributeMaterialsApi = { ...crud<Material>("/contact-attribute-materials"), names: () => http.get<Label<"name">[]>("/contact-attribute-materials/names") }
export const teamAssignmentMaterialsApi = { ...crud<Material>("/team-assignment-materials"), names: () => http.get<Label<"name">[]>("/team-assignment-materials/names") }
export const userAssignmentMaterialsApi = { ...crud<Material>("/user-assignment-materials"), names: () => http.get<Label<"name">[]>("/user-assignment-materials/names") }

export type MediaType = "image" | "video" | "audio" | "document"
export const mediaMaterialsApi = {
  list: (type: MediaType, params?: ListParams) => http.list<Material>(`/media-materials/${type}`, params),
  titles: (type: MediaType) => http.get<(Label<"title"> & { url: string })[]>(`/media-materials/${type}/titles`),
  upload: (type: MediaType, file: File, title: string) => {
    const form = new FormData()
    form.append("file", file)
    form.append("title", title)
    return http.upload<Material>(`/media-materials/upload/${type}`, form)
  },
  update: (id: string, body: Partial<Material>) => http.patch<Material>(`/media-materials/${id}`, body),
  remove: (id: string) => http.delete(`/media-materials/${id}`),
}

export const notificationsApi = {
  list: (params?: ListParams & { unread?: boolean; type?: string }) => http.list<NotificationItem>("/notifications", params),
  unreadCount: () => http.get<{ count: number }>("/notifications/unread-count"),
  readAll: () => http.patch("/notifications/read-all"),
  read: (ids: string[]) => http.patch("/notifications/read", { ids }),
  update: (id: string, body: { read: boolean }) => http.patch(`/notifications/${id}`, body),
  clear: () => http.delete("/notifications"),
  remove: (id: string) => http.delete(`/notifications/${id}`),
  simulate: () => http.post("/notifications/_simulate"),
}

export type NotificationEvent = "msg_received" | "chat_initiated" | "assigned_agent" | "assigned_team" | "assigned_message"
export type NotificationType = "conversation" | "appointment" | "campaign" | "payment" | "system" | "automation" | "call" | "order" | "template"

/** `/notification-preferences` (the caller's own, for the active business). `desktop` = push to browsers and phones. */
export interface NotificationPreferences {
  in_app_enabled: boolean
  allow_desktop: boolean
  allow_sound: boolean
  /** Play the ringtone in the browser when a WhatsApp call comes in. */
  call_sound?: boolean
  /** When off, new inbound WhatsApp calls don't ring this member. */
  available_to_take_calls?: boolean
  /** Types hidden from the bell and never pushed. */
  muted_types: NotificationType[]
  notification_sound?: string
  events: Record<NotificationEvent, { desktop: boolean; sound: boolean }>
  push_configured?: boolean
  vapid_public_key?: string | null
}
export type NotificationPreferencesBody = Partial<Pick<NotificationPreferences, "in_app_enabled" | "allow_desktop" | "allow_sound" | "call_sound" | "available_to_take_calls" | "muted_types" | "events">>
export const notificationPreferencesApi = {
  get: () => http.get<NotificationPreferences>("/notification-preferences"),
  update: (body: NotificationPreferencesBody) => http.patch<NotificationPreferences>("/notification-preferences", body),
}

export const pushApi = {
  subscribe: (body: PushSubscriptionJSON) => http.post("/push/subscribe", body),
  unsubscribe: (body: { endpoint: string }) => http.post("/push/unsubscribe", body),
  test: () => http.post("/push/test"),
}

export type BackupModule = "conversations" | "contacts" | "tags" | "canned_responses" | "text_materials"

export interface ChatImportBody {
  file: File
  country_code: string
  contact_no: string
  contact_name?: string
  /** Your name exactly as it appears in the exported chat; those lines become sent messages. */
  self_participant: string
  date_from: string
  date_to: string
  date_order?: "auto" | "dmy" | "mdy"
}

export const backupsApi = {
  /** Encrypted .zip of the chosen modules. */
  export: (body: { modules: BackupModule[]; email?: string }) => http.blob("/backups/export", undefined, "post", body),
  import: (file: File, mode: "merge" | "replace" = "merge") => {
    const form = new FormData()
    form.append("file", file)
    form.append("mode", mode)
    return http.upload<{ imported: Record<string, number>; skipped: Record<string, number> }>("/backups/import", form)
  },
  importChat: (body: ChatImportBody) => {
    const form = new FormData()
    for (const [k, v] of Object.entries(body)) if (v !== undefined && v !== "") form.append(k, v as string | Blob)
    return http.upload<{ conversation_id: string; contact_id: string; imported: { messages: number }; skipped: { duplicates: number } }>(
      "/backups/import-chat",
      form,
    )
  },
}

/** Account summary e-mail (Settings › Scheduled reports): `/account-report-schedules`. */
export interface ReportSchedule {
  id: string
  repeat_every: "day" | "week" | "month"
  /** Only for `week`. */
  report_day?: "monday" | "tuesday" | "wednesday" | "thursday" | "friday" | "saturday" | "sunday" | null
  /** "HH:MM" in `timezone`. */
  send_time?: string
  /** null = the business timezone. */
  timezone?: string | null
  recipients: string[]
  is_active?: boolean
  last_sent_at?: string | null
  next_sent_at?: string | null
  created_at?: string
}
export type ReportScheduleBody = Pick<ReportSchedule, "repeat_every" | "report_day" | "send_time" | "timezone" | "recipients" | "is_active">
export const accountReportSchedulesApi = {
  ...crud<ReportSchedule, ReportScheduleBody, Partial<ReportScheduleBody>>("/account-report-schedules"),
  /** The endpoint answers a plain array; wrap it as a single page. */
  list: async () => {
    const rows = await http.get<ReportSchedule[]>("/account-report-schedules")
    const items = Array.isArray(rows) ? rows : []
    return { items, pagination: { page: 1, per_page: items.length || 1, total: items.length, total_pages: 1 } }
  },
}

export const featureFlagsApi = {
  ...crud<{ id: string; key: string; enabled: boolean; description?: string }>("/feature-flags"),
  toggle: (id: string) => http.patch(`/feature-flags/${id}/toggle`),
  evaluate: (body: { keys: string[] }) => http.post<Record<string, boolean>>("/feature-flags/evaluate", body),
}

// ── Settings › Inbox & chatbot ───────────────────────────────────────────

/** Workspace-wide inbox rules: `/inbox-settings` (admins save). */
export interface InboxSettings {
  auto_assign_mode: "off" | "round_robin" | "least_busy"
  /** 0 = no cap. */
  max_open_per_agent: number
  /** 0 = never auto-solve. */
  auto_resolve_hours: number
  welcome_enabled: boolean
  welcome_message: string
  welcome_rule_id?: string | null
}
export const inboxSettingsApi = {
  get: () => http.get<InboxSettings>("/inbox-settings"),
  update: (body: Partial<Omit<InboxSettings, "welcome_rule_id">>) => http.put<InboxSettings>("/inbox-settings", body),
}

/** The signed-in member's own inbox preferences: `/team-inbox-settings`. */
export interface InboxPreferences {
  show_agent_name: boolean
  show_typing_indicator: boolean
  enable_whatsapp_call?: boolean
  call_request_language?: string
  auto_assignment_enabled?: boolean
}
export const inboxPreferencesApi = {
  get: () => http.get<InboxPreferences>("/team-inbox-settings"),
  update: (body: Partial<InboxPreferences>) => http.patch<InboxPreferences>("/team-inbox-settings", body),
}

/** Account-level chatbot behaviour: `/bot/chatbot-settings`. */
export interface ChatbotSettings {
  fallback_enabled: boolean
  fallback_message: string | null
  fallback_max_triggers: number
  timer_minutes: number
  exit_notification_enabled: boolean
  exit_notification_message: string | null
  exit_notification_minutes_before: number
  default_flow_id: string | null
}
export const chatbotSettingsApi = {
  get: () => http.get<ChatbotSettings>("/bot/chatbot-settings"),
  update: (body: Partial<ChatbotSettings>) => http.put<ChatbotSettings>("/bot/chatbot-settings", body),
}
