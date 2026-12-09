import { http } from "@/lib/http"
import type { Paginated } from "@/types/api"

/** Query params every /analytics/* endpoint accepts (dates are YYYY-MM-DD in the business timezone). */
export interface AnalyticsParams {
  from_date?: string
  to_date?: string
  team_id?: string
  /** Comma-separated user ids (inbox). */
  operator_ids?: string
  /** Comma-separated user ids (calls). */
  agent_ids?: string
}

export interface TablePage {
  page?: number
  limit?: number
  search?: string
  sort_by?: string
  sort_order?: "asc" | "desc"
}

interface RawPage<T> {
  data: T[]
  pagination: { page: number; limit: number; total: number }
}

/** The analytics tables answer `{data, pagination:{page,limit,total}}` inside the envelope. */
async function page<T>(url: string, params: Record<string, unknown>): Promise<Paginated<T>> {
  const raw = await http.get<RawPage<T> | T[]>(url, params)
  const rows = Array.isArray(raw) ? raw : Array.isArray(raw?.data) ? raw.data : []
  const p = Array.isArray(raw) ? undefined : raw?.pagination
  const limit = p?.limit || rows.length || 1
  const total = p?.total ?? rows.length
  return { items: rows, pagination: { page: p?.page ?? 1, per_page: limit, total, total_pages: Math.max(1, Math.ceil(total / limit)) } }
}

export interface FilterOption {
  id: string
  name: string
  email?: string
}

// ── Inbox ───────────────────────────────────────────────────────────────

export interface InboxOverview {
  open_tickets: number
  pending_tickets: number
  solved_tickets: number
  solved_by_bot: number
  solved_by_operator: number
  opened_tickets: number
  expired_tickets: number
  missed_chats: number
  average_first_response_time_seconds: number
  average_resolution_time_seconds: number
}

export interface InboxCharts {
  ticket_status_trend: { date: string; opened: number; pending: number; solved: number; solved_by_operator: number; solved_by_bot: number; expired: number; missed: number }[]
  ticket_duration_trend: { date: string; duration_minutes: number; ticket_count: number }[]
  status_totals: Record<string, number>
  tag_counts: { tag: string; count: number }[]
  frt_trend: { date: string; average_first_response_time_seconds: number }[]
  resolution_trend: { date: string; average_resolution_time_seconds: number }[]
}

export interface InboxMessageAnalytics {
  sent_received_trend: { date: string; sent: number; received: number }[]
  sent_by_type_trend: { date: string; session: number; campaign: number; sms: number }[]
  delivery_status: { sent: number; delivered: number; read: number; failed: number; unread: number }
  total_by_type: { service: number; marketing: number; utility: number; authentication: number; authentication_international: number }
}

export interface OperatorPerformanceRow {
  operator_id: string
  operator_name: string
  operator_email: string
  current_open_tickets: number
  current_pending_tickets: number
  tickets_assigned: number
  tickets_solved: number
  tickets_expired: number
  missed_chats: number
  average_first_response_time_seconds: number
  average_resolution_time_seconds: number
}

export type InboxExportType = "ticket_level" | "overview" | "operator_performance"

export const inboxAnalyticsApi = {
  filters: () => http.get<{ operators?: FilterOption[]; teams?: FilterOption[] }>("/analytics/inbox/filters"),
  overview: (params?: AnalyticsParams) => http.get<InboxOverview>("/analytics/inbox/overview", { ...params }),
  charts: (params?: AnalyticsParams) => http.get<InboxCharts>("/analytics/inbox/charts", { ...params }),
  messages: (params?: AnalyticsParams) => http.get<InboxMessageAnalytics>("/analytics/inbox/messages", { ...params }),
  operatorPerformance: (params: AnalyticsParams & TablePage) => page<OperatorPerformanceRow>("/analytics/inbox/operator-performance", { ...params }),
  export: (params: AnalyticsParams & { export_type: InboxExportType }) => http.blob("/analytics/inbox/export", { ...params }),
}

// ── WhatsApp calls ──────────────────────────────────────────────────────

export interface CallsOverview {
  total_call_volume: number
  outbound_attempted_calls: number
  outbound_connected_calls: number
  inbound_answered_calls: number
  total_inbound_calls: number
  missed_calls: number
  average_call_duration_seconds: number
  total_call_duration_seconds: number
  outbound_connection_rate: number
  inbound_missed_rate: number
}

export interface CallsCharts {
  call_volume_trend: { date: string; total_calls: number; inbound_answered: number; outbound_attempted: number; outbound_connected: number; missed_calls: number }[]
  duration_trend: { date: string; average_call_duration_seconds: number; total_call_duration_seconds: number }[]
  connection_rate_trend: { date: string; outbound_connection_rate: number; inbound_missed_rate: number }[]
}

export interface AgentPerformanceRow {
  agent_id: string
  agent_name: string
  agent_email: string
  total_calls_handled: number
  outbound_attempted_calls: number
  outbound_connected_calls: number
  inbound_answered_calls: number
  missed_calls: number
  average_call_duration_seconds: number
  total_call_duration_seconds: number
  outbound_connection_rate: number
  last_call_at: string | null
}

export type CallsExportType = "call_level" | "overview" | "agent_performance"

export const callAnalyticsApi = {
  filters: () => http.get<{ agents?: FilterOption[] }>("/analytics/whatsapp-calls/filters"),
  overview: (params?: AnalyticsParams) => http.get<CallsOverview>("/analytics/whatsapp-calls/overview", { ...params }),
  charts: (params?: AnalyticsParams) => http.get<CallsCharts>("/analytics/whatsapp-calls/charts", { ...params }),
  agentPerformance: (params: AnalyticsParams & TablePage) => page<AgentPerformanceRow>("/analytics/whatsapp-calls/agent-performance", { ...params }),
  export: (params: AnalyticsParams & { export_type: CallsExportType }) => http.blob("/analytics/whatsapp-calls/export", { ...params }),
}

// ── Weekly e-mailed report schedules ─────────────────────────────────────

export type Weekday = "monday" | "tuesday" | "wednesday" | "thursday" | "friday" | "saturday" | "sunday"

export interface AnalyticsReportSchedule {
  id: string
  recipients: string[]
  report_day: Weekday
  /** "HH:MM" local to `timezone`. */
  send_time: string
  timezone: string
  is_active: boolean
  last_sent_at?: string | null
  next_run_at?: string | null
  created_at?: string
}

export interface ReportScheduleBody {
  recipients: string[]
  report_day: Weekday
  send_time: string
  timezone: string
  is_active: boolean
}

function reportSchedules(base: string) {
  return {
    list: async () => {
      const rows = await http.get<AnalyticsReportSchedule[] | { data?: AnalyticsReportSchedule[] }>(`${base}/report-schedules`)
      return Array.isArray(rows) ? rows : (rows?.data ?? [])
    },
    create: (body: ReportScheduleBody) => http.post<AnalyticsReportSchedule>(`${base}/report-schedules`, body),
    update: (id: string, body: Partial<ReportScheduleBody>) => http.put<AnalyticsReportSchedule>(`${base}/report-schedules/${id}`, body),
    remove: (id: string) => http.delete(`${base}/report-schedules/${id}`),
  }
}

export const inboxReportSchedulesApi = reportSchedules("/analytics/inbox")
export const callReportSchedulesApi = reportSchedules("/analytics/whatsapp-calls")
