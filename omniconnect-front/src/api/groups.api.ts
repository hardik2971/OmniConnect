import { http } from "@/lib/http"
import type { ListParams } from "@/types/api"
import type { Group, Message } from "@/types/models"

export const groupsApi = {
  list: (params?: ListParams) => http.list<Group>("/groups", params),
  sync: () => http.post<{ synced: number }>("/groups/sync"),
  get: (id: string) =>
    http.get<Group & { participants?: { wa_id: string; name?: string | null; contact_id?: string | null; is_admin?: boolean; status?: string }[] }>(`/groups/${id}`),
  create: (body: { name: string; description?: string; participants?: string[] }) => http.post<Group>("/groups", body),
  update: (id: string, body: { name?: string; description?: string }) => http.put<Group>(`/groups/${id}`, body),
  messages: (id: string, params?: ListParams) => http.list<Message>(`/groups/${id}/messages`, params),
  send: (id: string, body: { text: string }) => http.post<Message>(`/groups/${id}/messages`, body),
  sendMedia: (id: string, file: File, caption?: string) => {
    const form = new FormData()
    form.append("file", file)
    if (caption) form.append("caption", caption)
    return http.upload<Message>(`/groups/${id}/media`, form)
  },
  sendTemplate: (id: string, body: { name: string; language: string; variables?: Record<string, string> }) =>
    http.post<Message>(`/groups/${id}/template`, body),
  pins: (id: string) => http.get<Message[]>(`/groups/${id}/pins`),
  pin: (id: string, messageId: string) => http.post(`/groups/${id}/messages/${messageId}/pin`),
  unpin: (id: string, messageId: string) => http.post(`/groups/${id}/messages/${messageId}/unpin`),
  removeParticipants: (id: string, participants: string[]) => http.delete(`/groups/${id}/participants`, { participants }),
  inviteLink: (id: string) => http.get<{ link: string }>(`/groups/${id}/invite-link`),
  resetInviteLink: (id: string) => http.post<{ link: string }>(`/groups/${id}/invite-link/reset`),
  joinRequests: (id: string) => http.get<{ wa_id: string; name?: string; requested_at?: string }[]>(`/groups/${id}/join-requests`),
  approve: (id: string, participants: string[]) => http.post(`/groups/${id}/join-requests/approve`, { participants }),
  reject: (id: string, participants: string[]) => http.post(`/groups/${id}/join-requests/reject`, { participants }),
  remove: (id: string) => http.delete(`/groups/${id}`),
}
