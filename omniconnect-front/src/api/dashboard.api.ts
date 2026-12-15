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
  /** Conversations with status open or pending. */
  open_conversations?: number
  /** Open/pending conversations with no assignee and no team. */
  unassigned_conversations?: number
  /** Echo of the requested range ("7d" | "30d" | "90d"). */
  range?: string
  /** One row per business-local day in the range, zero-filled. */
  messages_by_day?: { date: string; sent: number; received: number }[]
  /** Chats with at least one customer message in the range. */
  conversations_in_range?: number
  /** Of those, the ones a chatbot or the AI agent replied in. */
  automated_conversations?: number
  resolved_in_range?: number
  conversations_by_day?: { date: string; total: number; automated: number }[]
  messages_in_range?: { sent: number; delivered: number; failed: number }
  /** All campaigns sent in the range. */
  campaign_funnel?: { sent: number; delivered: number; opened: number; replied: number }
  recent_messages?: {
    id: string
    conversation_id: string
    contact_id?: string
    contact_name: string
    contact_phone?: string
    direction: "inbound" | "outbound"
    status: string
    type?: string | null
    text?: string | null
    created_at: string
    recent_message_count?: number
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
  overview: (params?: { range?: "7d" | "30d" | "90d" }) => http.get<DashboardOverview>("/dashboard/overview", params),
}
