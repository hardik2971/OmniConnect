import { http } from "@/lib/http"
import { crud } from "@/api/crud"
import type { ListParams } from "@/types/api"
import type { BusinessHours, NotificationItem, Team, User, WhatsAppBusinessAccount } from "@/types/models"

export interface UserBody {
  name: string
  email: string
  roles: string[]
  phone?: string
  password?: string
}

export const usersApi = {
  ...crud<User, UserBody, Partial<UserBody>>("/users"),
  names: () => http.get<{ id: string; name: string }[]>("/users/names"),
  resetPassword: (id: string) => http.post(`/users/${id}/reset-password`),
  logoutSessions: (id: string) => http.post(`/users/${id}/logout-sessions`),
  transferOwnership: (body: { user_id: string; password?: string }) => http.post("/users/transfer-ownership", body),
  uploadPicture: (file: File) => {
    const form = new FormData()
    form.append("file", file)
    return http.upload<{ url: string }>("/users/profile-picture", form)
  },
  removePicture: () => http.delete("/users/profile-picture"),
}

export const teamsApi = {
  ...crud<Team>("/teams"),
  names: () => http.get<{ id: string; name: string }[]>("/teams/names"),
  addMembers: (teamId: string, userIds: string[]) => http.post(`/teams/${teamId}/members`, { user_ids: userIds }),
  removeMember: (teamId: string, userId: string) => http.delete(`/teams/${teamId}/members/${userId}`),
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

export interface Material {
  id: string
  title?: string
  name?: string
  body?: string
  content?: string
  type?: string
  url?: string
  created_at?: string
  [key: string]: unknown
}

export const textMaterialsApi = { ...crud<Material>("/text-materials"), titles: () => http.get<string[]>("/text-materials/titles") }
export const notificationMaterialsApi = { ...crud<Material>("/notification-materials"), names: () => http.get<string[]>("/notification-materials/names") }
export const contactAttributeMaterialsApi = { ...crud<Material>("/contact-attribute-materials"), names: () => http.get<string[]>("/contact-attribute-materials/names") }
export const teamAssignmentMaterialsApi = { ...crud<Material>("/team-assignment-materials"), names: () => http.get<string[]>("/team-assignment-materials/names") }
export const userAssignmentMaterialsApi = { ...crud<Material>("/user-assignment-materials"), names: () => http.get<string[]>("/user-assignment-materials/names") }

export type MediaType = "image" | "video" | "audio" | "document"
export const mediaMaterialsApi = {
  list: (type: MediaType, params?: ListParams) => http.list<Material>(`/media-materials/${type}`, params),
  titles: (type: MediaType) => http.get<string[]>(`/media-materials/${type}/titles`),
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

export type NotificationPreferences = Record<string, boolean | string | Record<string, boolean>>
export const notificationPreferencesApi = {
  get: () => http.get<NotificationPreferences>("/notification-preferences"),
  update: (body: NotificationPreferences) => http.patch<NotificationPreferences>("/notification-preferences", body),
}

export const pushApi = {
  subscribe: (body: PushSubscriptionJSON) => http.post("/push/subscribe", body),
  unsubscribe: (body: { endpoint: string }) => http.post("/push/unsubscribe", body),
  test: () => http.post("/push/test"),
}

export const backupsApi = {
  export: (body: { modules: string[] }) => http.blob("/backups/export", undefined, "post", body),
  import: (file: File, mode: "merge" | "replace" = "merge") => {
    const form = new FormData()
    form.append("file", file)
    form.append("mode", mode)
    return http.upload<{ imported: Record<string, number> }>("/backups/import", form)
  },
  importChat: (file: File, contactId?: string) => {
    const form = new FormData()
    form.append("file", file)
    if (contactId) form.append("contact_id", contactId)
    return http.upload<{ messages: number }>("/backups/import-chat", form)
  },
}

export interface ReportSchedule {
  id: string
  name?: string
  frequency: "daily" | "weekly" | "monthly"
  recipients: string[]
  report?: string
  is_active?: boolean
  created_at?: string
}
export const accountReportSchedulesApi = crud<ReportSchedule>("/account-report-schedules")

export const featureFlagsApi = {
  ...crud<{ id: string; key: string; enabled: boolean; description?: string }>("/feature-flags"),
  toggle: (id: string) => http.patch(`/feature-flags/${id}/toggle`),
  evaluate: (body: { keys: string[] }) => http.post<Record<string, boolean>>("/feature-flags/evaluate", body),
}
