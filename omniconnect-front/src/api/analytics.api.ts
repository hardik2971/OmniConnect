import { http } from "@/lib/http"
import type { ListParams } from "@/types/api"

export interface AnalyticsParams {
  from?: string
  to?: string
  operator_id?: string
  team_id?: string
  [key: string]: string | undefined
}

export interface ChartPoint {
  date: string
  [series: string]: number | string
}

export const inboxAnalyticsApi = {
  filters: () => http.get<{ operators?: { id: string; name: string }[]; teams?: { id: string; name: string }[] }>("/analytics/inbox/filters"),
  overview: (params?: AnalyticsParams) => http.get<Record<string, number>>("/analytics/inbox/overview", params),
  charts: (params?: AnalyticsParams) => http.get<Record<string, ChartPoint[]>>("/analytics/inbox/charts", params),
  messages: (params?: AnalyticsParams & ListParams) => http.list<Record<string, unknown>>("/analytics/inbox/messages", params),
  operatorPerformance: (params?: AnalyticsParams) =>
    http.get<{ operator_id: string; name: string; conversations?: number; messages_sent?: number; avg_first_response_seconds?: number; avg_resolution_seconds?: number; solved?: number }[]>(
      "/analytics/inbox/operator-performance",
      params,
    ),
  export: (params?: AnalyticsParams) => http.blob("/analytics/inbox/export", params),
}

export const callAnalyticsApi = {
  filters: () => http.get<{ agents?: { id: string; name: string }[] }>("/analytics/whatsapp-calls/filters"),
  overview: (params?: AnalyticsParams) => http.get<Record<string, number>>("/analytics/whatsapp-calls/overview", params),
  charts: (params?: AnalyticsParams) => http.get<Record<string, ChartPoint[]>>("/analytics/whatsapp-calls/charts", params),
  agentPerformance: (params?: AnalyticsParams) =>
    http.get<{ agent_id: string; name: string; calls?: number; answered?: number; missed?: number; avg_duration_seconds?: number }[]>(
      "/analytics/whatsapp-calls/agent-performance",
      params,
    ),
  export: (params?: AnalyticsParams) => http.blob("/analytics/whatsapp-calls/export", params),
}

export interface AnalyticsReportSchedule {
  id: string
  name?: string
  frequency: "daily" | "weekly" | "monthly"
  recipients: string[]
  format?: "csv" | "pdf" | "xlsx"
  is_active?: boolean
  next_run_at?: string | null
  created_at?: string
}

export type ReportScheduleBody = Omit<AnalyticsReportSchedule, "id" | "created_at" | "next_run_at">

function reportSchedules(base: string) {
  return {
    list: () => http.get<AnalyticsReportSchedule[]>(`${base}/report-schedules`),
    create: (body: ReportScheduleBody) => http.post<AnalyticsReportSchedule>(`${base}/report-schedules`, body),
    update: (id: string, body: Partial<ReportScheduleBody>) => http.put<AnalyticsReportSchedule>(`${base}/report-schedules/${id}`, body),
    remove: (id: string) => http.delete(`${base}/report-schedules/${id}`),
  }
}

export const inboxReportSchedulesApi = reportSchedules("/analytics/inbox")
export const callReportSchedulesApi = reportSchedules("/analytics/whatsapp-calls")
