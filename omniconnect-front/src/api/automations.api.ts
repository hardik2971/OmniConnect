import { http } from "@/lib/http"
import { crud } from "@/api/crud"
import type { ListParams } from "@/types/api"
import type { BotFlow, Drip, DripStep, Rule, RuleFilterConditions, Sequence, SequenceStep, WhatsAppFlow } from "@/types/models"

/** POST/PATCH /rules body (RuleController::rulesFor). */
export interface RuleBody {
  name: string
  trigger_type: string
  attribute_key_id?: string | null
  filter_conditions?: RuleFilterConditions | null
  action_type: string
  action_config?: Record<string, unknown> | null
  is_active?: boolean
}

export const rulesApi = {
  ...crud<Rule, RuleBody, Partial<RuleBody>>("/rules"),
  toggle: (id: string, isActive: boolean) => http.patch<Rule>(`/rules/${id}/toggle`, { is_active: isActive }),
  duplicate: (id: string) => http.post<Rule>(`/rules/${id}/duplicate`),
}

type StepBody<T> = Omit<T, "message_template" | "text_material" | "media_material">
/** POST/PATCH /drips body (DripService::rules): steps go in `messages`. */
export interface DripBody {
  name: string
  stop_on_reply?: boolean
  is_active?: boolean
  messages: StepBody<DripStep>[]
}
/** POST/PATCH /sequences body (SequenceService::rules). */
export interface SequenceBody {
  name: string
  stop_on_reply?: boolean
  is_active?: boolean
  steps: StepBody<SequenceStep>[]
}

export const dripsApi = {
  ...crud<Drip, DripBody, Partial<DripBody>>("/drips"),
  names: () => http.get<{ id: string; name: string }[]>("/drips/names"),
}

export const sequencesApi = {
  ...crud<Sequence, SequenceBody, Partial<SequenceBody>>("/sequences"),
  names: () => http.get<{ id: string; name: string }[]>("/sequences/names"),
  enroll: (id: string, contactIds: string[]) =>
    http.post<{ enrolled: number; skipped: { contact_id: string; reason: string }[] }>(`/sequences/${id}/enroll`, { contact_ids: contactIds }),
}

/** A node as the save/import endpoints take it: `client_id` + node_type + bot_nodes columns. */
export interface BotGraphNode {
  client_id: string
  node_type: string
  label?: string | null
  position_x: number
  position_y: number
  is_start_node: boolean
  [column: string]: unknown
}
/** Edges reference nodes by client_id (or an existing node id); condition_value picks the source branch. */
export interface BotGraphEdge {
  source_node_id: string
  target_node_id: string
  condition_value: string | null
  label?: string | null
  sort_order?: number
}
export interface BotFlowFields {
  name: string
  description?: string | null
  trigger_keywords?: string[] | null
  trigger_match?: "exact" | "contains"
  is_active?: boolean
}
export interface ChatbotTemplate {
  id: string
  slug?: string
  name: string
  description?: string | null
  category?: string | null
  industry?: string[] | null
  metrics?: string | null
  flow: {
    nodes: ({ id: string; node_type: string; position_x?: number; position_y?: number; is_start_node?: boolean } & Record<string, unknown>)[]
    edges: { id?: string; source_node_id: string; target_node_id: string; condition_value?: string | null }[]
  }
}
/** POST /ai/generate-flow: nodes carry generator-local `key`s; `available: false` = AI not configured. */
export interface GeneratedFlow {
  available?: boolean
  name?: string
  description?: string
  nodes: ({ key: string; node_type: string; is_start_node?: boolean } & Record<string, unknown>)[]
  edges: { source_key: string; target_key: string; condition_value: string | null }[]
}
export interface BotMediaUpload {
  id: string
  url: string
  sys_filename: string
  filename: string
  media_type: "image" | "video" | "document"
}
export interface WebhookTestResult {
  status: number
  status_text?: string
  body: string
  duration_ms?: number
  resolved_variables?: { name: string; value: string; target_type?: string; kind?: string }[]
}

export const botApi = {
  list: (params?: ListParams) => http.list<BotFlow>("/bot/flows", params),
  get: (id: string) => http.get<BotFlow>(`/bot/flows/${id}`),
  create: (body: BotFlowFields) => http.post<BotFlow>("/bot/flows", body),
  update: (id: string, body: Partial<BotFlowFields>) => http.patch<BotFlow>(`/bot/flows/${id}`, body),
  save: (id: string, body: { nodes: BotGraphNode[]; edges: BotGraphEdge[] }) => http.put<BotFlow>(`/bot/flows/${id}/save`, body),
  duplicate: (id: string) => http.post<BotFlow>(`/bot/flows/${id}/duplicate`),
  remove: (id: string) => http.delete(`/bot/flows/${id}`),
  uploadMedia: (id: string, file: File) => {
    const form = new FormData()
    form.append("file", file)
    return http.upload<BotMediaUpload>(`/bot/flows/${id}/upload-media`, form)
  },
  triggerConversation: (id: string, body: { conversation_id: string }) => http.post(`/bot/flows/${id}/trigger-conversation`, body),
  import: (body: BotFlowFields & { nodes: BotGraphNode[]; edges: BotGraphEdge[] }) => http.post<BotFlow>("/bot/flows/import", body),
  testWebhook: (body: {
    url: string
    method: string
    headers?: { key: string; value: string }[]
    query_params?: { key: string; value: string }[]
    body_type?: string
    body_template?: string | null
    body_content_type?: string | null
    response_variables?: { variableName: string; responsePath?: string; targetType?: string }[]
  }) => http.post<WebhookTestResult>("/bot/webhook/test", body),
  settings: () => http.get<Record<string, unknown>>("/bot/chatbot-settings"),
  updateSettings: (body: Record<string, unknown>) => http.put("/bot/chatbot-settings", body),
}

export const chatbotTemplatesApi = {
  list: () => http.get<ChatbotTemplate[]>("/chatbot-templates"),
}

export const whatsappFlowsApi = {
  ...crud<WhatsAppFlow>("/whatsapp-flows"),
  published: () => http.get<WhatsAppFlow[]>("/whatsapp-flows/published"),
  sync: () => http.post<{ synced: number }>("/whatsapp-flows/sync"),
}

/** GET /ai/status: which AI features this server can run. */
export interface AiStatus {
  configured: boolean
  image_configured: boolean
  features?: Record<string, boolean>
}
export type AiTemplateCategory = "MARKETING" | "UTILITY" | "AUTHENTICATION"
export type AiTone = "friendly" | "professional" | "urgent" | "playful"
export interface AiComplianceIssue {
  severity: "high" | "medium" | "low"
  message: string
}
export interface AiComplianceResult {
  available?: boolean
  compliant: boolean
  issues: AiComplianceIssue[]
}
export interface AiAgentKnowledge {
  available: boolean
  knowledge: { file_name: string | null; content: string; updated_at: string | null } | null
  knowledge_base_entries?: number
}

export const aiApi = {
  status: () => http.get<AiStatus>("/ai/status"),
  generateImage: (body: { prompt: string }) => http.post<{ image_base64: string; mime_type: string }>("/ai/generate-image", body),
  campaignCopy: (body: { brief: string; category?: AiTemplateCategory; tone?: AiTone; language?: string }) =>
    http.post<{ available: boolean; body: string; footer: string }>("/ai/campaign-copy", body),
  complianceCheck: (body: { body: string; category?: string }) => http.post<AiComplianceResult>("/ai/compliance-check", body),
  generateFlow: (body: { goal: string; language?: string }) => http.post<GeneratedFlow>("/ai/generate-flow", body),
  knowledge: () => http.get<AiAgentKnowledge>("/ai/agent/knowledge"),
  saveKnowledge: (body: { content: string; file_name?: string }) =>
    http.put<{ knowledge: AiAgentKnowledge["knowledge"] }>("/ai/agent/knowledge", body),
  deleteKnowledge: () => http.delete<{ removed: boolean }>("/ai/agent/knowledge"),
  ask: (body: { question: string; history?: { role: "user" | "assistant"; content: string }[] }) =>
    http.post<{ available: boolean; hasKnowledge: boolean; answer: string }>("/ai/agent/ask", body),
  triggerConversation: (body: { conversation_id: string }) => http.post("/ai/agent/trigger-conversation", body),
  suggestReply: (body: { conversation_id: string }) =>
    http.post<{ available: boolean; hasKnowledge: boolean; suggestion: string }>("/ai/agent/suggest-reply", body),
}
