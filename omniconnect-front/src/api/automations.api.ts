import { http } from "@/lib/http"
import { crud } from "@/api/crud"
import type { ListParams } from "@/types/api"
import type { BotFlow, BotRun, BotTrigger, Drip, DripStep, FlowSubmission, Rule, RuleFilterConditions, Sequence, SequenceStep, WhatsAppFlow } from "@/types/models"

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
  trigger_type?: BotTrigger
  voice?: string | null
  is_active?: boolean
}
export interface BotGraph {
  nodes: BotGraphNode[]
  edges: BotGraphEdge[]
}
/** One thing the chatbot did in a dry run. */
export interface SimulationStep {
  node_id: string
  node_type: string
  kind: "message" | "action" | "branch" | "note"
  text: string
  options: string[]
}
export interface Simulation {
  steps: SimulationStep[]
  status: "waiting" | "completed" | "handed_off" | "error"
  error: string | null
  /**
   * `reply`: the customer writes (or picks an option); `outcome`: pick what happens, send its id back;
   * `keys` (voice flows): the caller presses keys, typed or picked (the id is sent back as the outcome).
   */
  waiting: { kind: "reply" | "outcome" | "keys"; options: { id: string | null; label: string }[] } | null
  /** Pass back unchanged to continue. */
  state: Record<string, unknown> | null
  variables: Record<string, string>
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
  media_type: "image" | "video" | "document" | "audio"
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
  /** Changes of a live chatbot that customers don't see until `publish`. */
  saveDraft: (id: string, body: BotGraph) => http.put<BotFlow>(`/bot/flows/${id}/draft`, body),
  discardDraft: (id: string) => http.delete<BotFlow>(`/bot/flows/${id}/draft`),
  /** Saves the graph and makes the chatbot live, if nothing is missing. */
  publish: (id: string, body: BotGraph) => http.post<BotFlow>(`/bot/flows/${id}/publish`, body),
  /** Dry run: sends nothing and changes nothing. */
  simulate: (id: string, body: BotGraph & { contact_id?: string; message?: string; outcome?: string; state?: Record<string, unknown> | null }) =>
    http.post<Simulation>(`/bot/flows/${id}/simulate`, body),
  duplicate: (id: string) => http.post<BotFlow>(`/bot/flows/${id}/duplicate`),
  /** Every time the chatbot ran, newest first. */
  runs: (id: string, params?: ListParams & { status?: string }) => http.list<BotRun>(`/bot/flows/${id}/runs`, params),
  remove: (id: string) => http.delete(`/bot/flows/${id}`),
  uploadMedia: (id: string, file: File) => {
    const form = new FormData()
    form.append("file", file)
    return http.upload<BotMediaUpload>(`/bot/flows/${id}/upload-media`, form)
  },
  /** The phone numbers a voice flow answers (administrators). */
  phoneLines: (id: string, phoneLineIds: string[]) => http.put<BotFlow>(`/bot/flows/${id}/phone-lines`, { phone_line_ids: phoneLineIds }),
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
  duplicate: (id: string) => http.post<WhatsAppFlow>(`/whatsapp-flows/${id}/duplicate`),
  /** Only reaches a number that messaged the business in the last 24 hours. */
  test: (id: string, body: { phone: string; body: string; button_text?: string | null }) => http.post<{ conversation_id: string }>(`/whatsapp-flows/${id}/test`, body),
  submissions: (id: string, params?: ListParams & { include_test?: string }) => http.list<FlowSubmission>(`/whatsapp-flows/${id}/submissions`, params),
  exportSubmissions: (id: string, params?: { search?: string; include_test?: string }) => http.blob(`/whatsapp-flows/${id}/submissions/export`, { ...params }),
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
  /** The whole graph with the asked change; kept steps keep their client_id as `key`. Nothing is saved. */
  editFlow: (body: BotGraph & { instruction: string }) => http.post<GeneratedFlow>("/ai/edit-flow", body),
  knowledge: () => http.get<AiAgentKnowledge>("/ai/agent/knowledge"),
  saveKnowledge: (body: { content: string; file_name?: string }) =>
    http.put<{ knowledge: AiAgentKnowledge["knowledge"] }>("/ai/agent/knowledge", body),
  deleteKnowledge: () => http.delete<{ removed: boolean }>("/ai/agent/knowledge"),
  ask: (body: { question: string; history?: { role: "user" | "assistant"; content: string }[]; ai_chatbot_id?: string }) =>
    http.post<{ available: boolean; hasKnowledge: boolean; answer: string; sources?: string[] }>("/ai/agent/ask", body),
  triggerConversation: (body: { conversation_id: string }) => http.post("/ai/agent/trigger-conversation", body),
  rewrite: (body: { text: string; tone: RewriteTone }) => http.post<{ text: string }>("/ai/agent/rewrite", body),
  suggestReply: (body: { conversation_id: string }) =>
    /** `suggestions` holds up to 3 options; `suggestion` is the first (kept for older callers). */
    http.post<{ available: boolean; hasKnowledge: boolean; suggestion: string; suggestions?: string[] }>("/ai/agent/suggest-reply", body),
}

/** Tones of `POST /ai/agent/rewrite`. */
export type RewriteTone = "professional" | "friendly" | "concise" | "empathetic"
