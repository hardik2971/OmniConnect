import { client, http } from "@/lib/http"
import type { ApiEnvelope, ListParams, Paginated } from "@/types/api"
import type { ApiToken, IntegrationStatus, WebhookEndpoint } from "@/types/models"

/** GET /connectors/api/logs row. */
export interface ApiLog {
  id: string
  connector_api_token_id?: string | null
  token_name?: string | null
  method: string
  endpoint: string
  status_code: number | null
  ip_address?: string | null
  user_agent?: string | null
  response_time_ms?: number | null
  error_message?: string | null
  request_body?: unknown
  response_summary?: unknown
  created_at: string
}

/** GET /connectors/api/scopes — scopes grouped for the token dialog (source: ConnectorScopes). */
export interface ScopeGroup {
  group: string
  scopes: { scope: string; description: string }[]
}

export interface ApiUsage {
  current_month: string
  limit_tier: string | null
  monthly_limit: number | null
  monthly_used: number
  monthly_remaining: number | null
  total_calls: number
  successful_calls: number
  failed_calls: number
  rate_limited_calls: number
  rate_limit_window_seconds: number | null
  rate_limits_by_group: Record<string, number> | null
  current_subscription_plan: string | null
  has_custom_override: boolean
  last_call_at: string | null
}

export interface ApiLimits {
  active: boolean
  limit_tier: string | null
  monthly_api_call_limit: number | null
  rate_limit_window_seconds: number
  rate_limits_by_group: Record<string, number>
  source: string
  has_custom_override: boolean
}

export interface ApiLogStats {
  days: number
  total: number
  success_rate: number | null
  average_ms: number | null
  by_class: Record<"2xx" | "3xx" | "4xx" | "5xx", number>
}

export type TokenStatusFilter = "active" | "paused" | "expired" | "revoked" | "all"
export type TokenCounts = Record<TokenStatusFilter, number>

export interface CreateTokenBody {
  name: string
  scopes: string[]
  expires_at?: string | null
  allowed_ips?: string[]
}

export const connectorApiApi = {
  scopes: () => http.get<ScopeGroup[]>("/connectors/api/scopes"),
  /** Paginated tokens. `status` defaults to active on the API; `counts` holds the total per status. */
  tokens: async (params?: ListParams & { status?: TokenStatusFilter }): Promise<Paginated<ApiToken> & { counts?: TokenCounts }> => {
    const res = await client.get<ApiEnvelope<ApiToken[]> & { counts?: TokenCounts }>("/connectors/api/tokens", { params })
    const items = Array.isArray(res.data?.data) ? res.data.data : []
    return {
      items,
      pagination: res.data?.pagination ?? { page: 1, per_page: items.length, total: items.length, total_pages: 1 },
      counts: res.data?.counts,
    }
  },
  logs: (params?: ListParams & { status?: string; token_id?: string }) => http.list<ApiLog>("/connectors/api/logs", params),
  usage: () => http.get<ApiUsage>("/connectors/api/usage"),
  limits: () => http.get<ApiLimits>("/connectors/api/limits"),
  createToken: (body: CreateTokenBody) => http.post<ApiToken>("/connectors/api/tokens", body),
  logStats: (params?: { days?: number; token_id?: string }) => http.get<ApiLogStats>("/connectors/api/logs/stats", params),
  updateToken: (id: string, body: { allowed_ips?: string[]; is_active?: boolean }) => http.patch<ApiToken>(`/connectors/api/tokens/${id}`, body),
  revokeToken: (id: string) => http.delete(`/connectors/api/tokens/${id}`),
}

/** GET /connectors/webhooks/logs row (also returned by POST /connectors/webhooks/{id}/test). */
export interface WebhookLog {
  id: string
  connector_webhook_id?: string | null
  url: string
  event_type: string
  status_code: number | null
  retries_count: number
  request_payload?: unknown
  response_body?: string | null
  response_time_ms?: number | null
  last_attempt_at?: string | null
  created_by_user?: { id: string; name: string; email?: string } | null
  created_at: string
}

export interface WebhookBody {
  name?: string | null
  url: string
  status: "enabled" | "disabled"
  event_types: string[]
  secret?: string
}

export const connectorWebhooksApi = {
  events: () => http.get<{ value: string; label: string }[]>("/connectors/webhooks/events"),
  numbers: () => http.get<{ id: string; display_name: string; phone_number: string }[]>("/connectors/webhooks/numbers"),
  logs: (params?: ListParams & { webhook_id?: string; event_type?: string }) => http.list<WebhookLog>("/connectors/webhooks/logs", params),
  /** Sends a failed delivery again. */
  retry: (logId: string) => http.post<WebhookLog>(`/connectors/webhooks/logs/${logId}/retry`),
  list: (params?: ListParams) => http.list<WebhookEndpoint>("/connectors/webhooks", params),
  create: (body: WebhookBody) => http.post<WebhookEndpoint>("/connectors/webhooks", body),
  update: (id: string, body: Partial<WebhookBody> & { regenerate_secret?: boolean }) => http.patch<WebhookEndpoint>(`/connectors/webhooks/${id}`, body),
  remove: (id: string) => http.delete(`/connectors/webhooks/${id}`),
  test: (id: string) => http.post<WebhookLog & { success: boolean }>(`/connectors/webhooks/${id}/test`),
}

type SyncTally = { created: number; updated: number; linked: number; skipped: number; failed: number }

export interface HubspotStatus extends IntegrationStatus {
  configured?: boolean
  hub_id?: string | null
  hub_domain?: string | null
  scope?: string | null
}

export const hubspotApi = {
  connect: () => http.get<{ url: string }>("/connectors/hubspot/connect"),
  status: () => http.get<HubspotStatus>("/connectors/hubspot/status"),
  disconnect: () => http.post("/connectors/hubspot/disconnect"),
  sync: () => http.post<{ imported: SyncTally; exported: SyncTally }>("/connectors/hubspot/sync"),
}

export interface GoogleSheetTab {
  sheet_id: number | null
  title: string | null
  index: number | null
  row_count: number | null
  column_count: number | null
}

export interface GoogleSpreadsheetMeta {
  spreadsheet_id: string
  title: string | null
  tabs: GoogleSheetTab[]
}

export const googleApi = {
  connect: () => http.get<{ url: string }>("/connectors/google/connect"),
  status: () => http.get<IntegrationStatus>("/connectors/google/status"),
  disconnect: () => http.post("/connectors/google/disconnect"),
  /** `spreadsheet` accepts a full Google Sheets URL or a bare spreadsheet id. */
  sheetMetadata: (body: { spreadsheet: string }) => http.post<GoogleSpreadsheetMeta>("/connectors/google/sheets/metadata", body),
  readSheet: (body: { spreadsheet: string; range: string }) =>
    http.post<{ range: string; values: string[][] }>("/connectors/google/sheets/read", body),
}

export type CrmProvider = "hubspot" | "salesforce" | "zoho"

export interface CrmFieldMapRow {
  /** One of our fields (`name`, `email`…) or `attribute:<name>` for a custom contact attribute. */
  source: string
  /** The CRM's own field name. */
  target: string
}

/** GET …/field-mapping: the mapping in use, our fields and the CRM's writable fields (read live from the CRM). */
export interface CrmFieldMapping {
  provider: CrmProvider
  is_default: boolean
  mapping: CrmFieldMapRow[]
  default_mapping: CrmFieldMapRow[]
  /** At least one of these of our fields must stay mapped: contacts are matched by them. */
  identity_fields: string[]
  our_fields: { key: string; label: string; custom: boolean }[]
  crm_fields: { name: string; label: string; type: string; required: boolean }[]
  fields_error: string | null
  /** The connection was made without permission to read the CRM's fields: connect it again. */
  needs_reconnect: boolean
}

const mappingPath = (p: CrmProvider) => (p === "hubspot" ? "/connectors/hubspot/field-mapping" : `/connected-accounts/${p}/field-mapping`)

export const crmMappingApi = {
  get: (p: CrmProvider) => http.get<CrmFieldMapping>(mappingPath(p)),
  /** `null` goes back to the built-in matching. */
  save: (p: CrmProvider, mapping: CrmFieldMapRow[] | null) => http.put<Omit<CrmFieldMapping, "our_fields" | "crm_fields" | "fields_error" | "needs_reconnect">>(mappingPath(p), { mapping }),
}
