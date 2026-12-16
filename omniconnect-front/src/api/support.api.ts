import { client, http } from "@/lib/http"
import type { ApiEnvelope, ListParams, Paginated } from "@/types/api"
import type { DealPriority, DeskTicket, SupportTicket, TicketCategory, TicketStatus } from "@/types/crm"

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

type TicketCounts = Partial<Record<TicketStatus | "all", number>>
type TicketParams = ListParams & { status?: string }

async function listTickets<T extends SupportTicket>(path: string, params?: TicketParams): Promise<Paginated<T> & { counts?: TicketCounts }> {
  const res = await client.get<ApiEnvelope<T[]> & { counts?: TicketCounts }>(path, { params })
  const items = res.data?.data ?? []
  return {
    items,
    pagination: res.data?.pagination ?? { page: 1, per_page: items.length, total: items.length, total_pages: 1 },
    counts: res.data?.counts,
  }
}

export const supportTicketsApi = {
  list: (params?: TicketParams) => listTickets<SupportTicket>("/support-tickets", params),
  get: (id: string) => http.get<SupportTicket>(`/support-tickets/${id}`),
  create: (body: TicketBody) => http.upload<SupportTicket>("/support-tickets", toForm(body)),
  reply: (id: string, body: { body: string; attachment?: File | null }) => http.upload<SupportTicket>(`/support-tickets/${id}/messages`, toForm(body)),
  close: (id: string) => http.post<SupportTicket>(`/support-tickets/${id}/close`),
  attachment: (id: string, messageId: string) => http.blob(`/support-tickets/${id}/messages/${messageId}/attachment`),
}

/** The OmniConnect team's side: tickets of every workspace (support agents only). */
export const supportDeskApi = {
  list: (params?: TicketParams) => listTickets<DeskTicket>("/support-desk/tickets", params),
  get: (id: string) => http.get<DeskTicket>(`/support-desk/tickets/${id}`),
  reply: (id: string, body: { body: string; resolve: boolean }) => http.post<DeskTicket>(`/support-desk/tickets/${id}/messages`, body),
  attachment: (id: string, messageId: string) => http.blob(`/support-desk/tickets/${id}/messages/${messageId}/attachment`),
}
