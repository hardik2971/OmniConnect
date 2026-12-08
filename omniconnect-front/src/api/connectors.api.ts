import { http } from "@/lib/http"
import type { ListParams } from "@/types/api"
import type { ApiToken, IntegrationStatus, WebhookEndpoint } from "@/types/models"

export interface ApiLog {
  id: string
  method: string
  path: string
  status_code: number
  duration_ms?: number
  token_name?: string | null
  ip?: string | null
  created_at: string
}

export const connectorApiApi = {
  scopes: () => http.get<{ key: string; label?: string; description?: string }[] | string[]>("/connectors/api/scopes"),
  tokens: (params?: ListParams) => http.list<ApiToken>("/connectors/api/tokens", params),
  logs: (params?: ListParams & { status?: string; token_id?: string }) => http.list<ApiLog>("/connectors/api/logs", params),
  usage: () => http.get<{ requests_today?: number; requests_month?: number; by_day?: { date: string; count: number }[] }>("/connectors/api/usage"),
  limits: () => http.get<{ rate_limit_per_minute?: number; monthly_quota?: number; max_tokens?: number }>("/connectors/api/limits"),
  createToken: (body: { name: string; scopes: string[]; expires_at?: string | null }) => http.post<ApiToken>("/connectors/api/tokens", body),
  revokeToken: (id: string) => http.delete(`/connectors/api/tokens/${id}`),
}

export interface WebhookLog {
  id: string
  webhook_id?: string
  event: string
  url?: string
  status_code?: number | null
  success?: boolean
  attempts?: number
  duration_ms?: number
  response_body?: string | null
  created_at: string
}

export const connectorWebhooksApi = {
  events: () => http.get<{ key: string; label?: string; description?: string }[] | string[]>("/connectors/webhooks/events"),
  numbers: () => http.get<{ id: string; display_phone_number: string }[]>("/connectors/webhooks/numbers"),
  logs: (params?: ListParams & { webhook_id?: string; event?: string }) => http.list<WebhookLog>("/connectors/webhooks/logs", params),
  list: (params?: ListParams) => http.list<WebhookEndpoint>("/connectors/webhooks", params),
  create: (body: Partial<WebhookEndpoint>) => http.post<WebhookEndpoint>("/connectors/webhooks", body),
  update: (id: string, body: Partial<WebhookEndpoint>) => http.patch<WebhookEndpoint>(`/connectors/webhooks/${id}`, body),
  remove: (id: string) => http.delete(`/connectors/webhooks/${id}`),
}

export const hubspotApi = {
  connect: () => http.get<{ url: string }>("/connectors/hubspot/connect"),
  status: () => http.get<IntegrationStatus>("/connectors/hubspot/status"),
  disconnect: () => http.post("/connectors/hubspot/disconnect"),
  sync: () => http.post<{ synced?: number }>("/connectors/hubspot/sync"),
}

export const googleApi = {
  connect: () => http.get<{ url: string }>("/connectors/google/connect"),
  status: () => http.get<IntegrationStatus>("/connectors/google/status"),
  disconnect: () => http.post("/connectors/google/disconnect"),
  sheetMetadata: (body: { spreadsheet_id: string }) =>
    http.post<{ title: string; sheets: { title: string; sheet_id?: number }[] }>("/connectors/google/sheets/metadata", body),
  readSheet: (body: { spreadsheet_id: string; range: string }) => http.post<{ values: string[][] }>("/connectors/google/sheets/read", body),
}
