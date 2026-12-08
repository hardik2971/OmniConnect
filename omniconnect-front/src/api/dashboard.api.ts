import { http } from "@/lib/http"

export interface DashboardOverview {
  total_contacts?: number
  contacts_added_this_month?: number
  contacts_added_last_month?: number
  contacts_added_last_24_hours?: number
  messages_sent?: number
  messages_sent_this_week?: number
  messages_sent_last_week?: number
  live_campaigns?: number
  scheduled_campaigns?: number
  active_campaigns?: number
  response_rate?: number
  response_rate_last_week?: number
  average_response_time_seconds?: number
  bot_conversations?: number
  open_conversations?: number
  unassigned_conversations?: number
  messages_by_day?: { date: string; sent: number; received: number }[]
  recent_messages?: {
    id: string
    conversation_id: string
    contact_name: string
    contact_phone?: string
    direction: "in" | "out"
    status: string
    text?: string | null
    created_at: string
  }[]
  campaigns?: {
    id: string
    name: string
    status: string
    sent: number
    opened?: number
    replied?: number
    open_rate?: number
    reply_rate?: number
    progress_percent?: number
  }[]
}

export const dashboardApi = {
  overview: (params?: { range?: string }) => http.get<DashboardOverview>("/dashboard/overview", params),
}
