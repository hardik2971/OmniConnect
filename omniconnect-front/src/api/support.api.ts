import { client, http } from "@/lib/http"
import type { ApiEnvelope, ListParams, Paginated } from "@/types/api"
import type { DealPriority, SupportTicket, TicketCategory, TicketStatus } from "@/types/crm"

export interface TicketBody {
  subject: string
  category: TicketCategory
  priority: DealPriority
  body: string
  attachment?: File | null
}

const toForm = (body: object) => {
  const form = new FormData()
  for (const [k, v] of Object.entries(body)) if (v !== null && v !== undefined && v !== "") form.append(k, v as string | Blob)
  return form
}

export const supportTicketsApi = {
  list: async (params?: ListParams & { status?: string }): Promise<Paginated<SupportTicket> & { counts?: Partial<Record<TicketStatus, number>> }> => {
    const res = await client.get<ApiEnvelope<SupportTicket[]> & { counts?: Partial<Record<TicketStatus, number>> }>("/support-tickets", { params })
    const items = res.data?.data ?? []
    return {
      items,
      pagination: res.data?.pagination ?? { page: 1, per_page: items.length, total: items.length, total_pages: 1 },
      counts: res.data?.counts,
    }
  },
  get: (id: string) => http.get<SupportTicket>(`/support-tickets/${id}`),
  create: (body: TicketBody) => http.upload<SupportTicket>("/support-tickets", toForm(body)),
  reply: (id: string, body: { body: string; attachment?: File | null }) => http.upload<SupportTicket>(`/support-tickets/${id}/messages`, toForm(body)),
  close: (id: string) => http.post<SupportTicket>(`/support-tickets/${id}/close`),
  attachment: (id: string, messageId: string) => http.blob(`/support-tickets/${id}/messages/${messageId}/attachment`),
}
