import { http } from "@/lib/http"
import { crud } from "@/api/crud"
import type { ListParams } from "@/types/api"
import type { BotEdge, BotFlow, BotNode, Drip, Rule, WhatsAppFlow } from "@/types/models"

export const rulesApi = {
  ...crud<Rule>("/rules"),
  toggle: (id: string) => http.patch<Rule>(`/rules/${id}/toggle`),
  duplicate: (id: string) => http.post<Rule>(`/rules/${id}/duplicate`),
}

export const dripsApi = {
  ...crud<Drip>("/drips"),
  names: () => http.get<{ id: string; name: string }[]>("/drips/names"),
}

export const sequencesApi = {
  ...crud<Drip>("/sequences"),
  names: () => http.get<{ id: string; name: string }[]>("/sequences/names"),
}

export const botApi = {
  list: (params?: ListParams) => http.list<BotFlow>("/bot/flows", params),
  get: (id: string) => http.get<BotFlow>(`/bot/flows/${id}`),
  create: (body: { name: string; description?: string; template_id?: string; trigger_type?: string; keywords?: string[] }) =>
    http.post<BotFlow>("/bot/flows", body),
  update: (id: string, body: Partial<BotFlow>) => http.patch<BotFlow>(`/bot/flows/${id}`, body),
  save: (id: string, body: { nodes: BotNode[]; edges: BotEdge[]; name?: string }) => http.put<BotFlow>(`/bot/flows/${id}/save`, body),
  duplicate: (id: string) => http.post<BotFlow>(`/bot/flows/${id}/duplicate`),
  remove: (id: string) => http.delete(`/bot/flows/${id}`),
  uploadMedia: (id: string, file: File) => {
    const form = new FormData()
    form.append("file", file)
    return http.upload<{ url: string }>(`/bot/flows/${id}/upload-media`, form)
  },
  triggerConversation: (id: string, body: { conversation_id?: string; contact_id?: string }) =>
    http.post(`/bot/flows/${id}/trigger-conversation`, body),
  import: (body: { name: string; nodes: BotNode[]; edges: BotEdge[] }) => http.post<BotFlow>("/bot/flows/import", body),
  testWebhook: (body: { url: string; method: string; headers?: Record<string, string>; body?: unknown }) =>
    http.post<{ status: number; body: unknown }>("/bot/webhook/test", body),
  settings: () => http.get<Record<string, unknown>>("/bot/chatbot-settings"),
  updateSettings: (body: Record<string, unknown>) => http.put("/bot/chatbot-settings", body),
}

export const chatbotTemplatesApi = {
  list: () => http.get<{ id: string; name: string; description?: string; category?: string }[]>("/chatbot-templates"),
}

export const whatsappFlowsApi = {
  ...crud<WhatsAppFlow>("/whatsapp-flows"),
  published: () => http.get<WhatsAppFlow[]>("/whatsapp-flows/published"),
  sync: () => http.post<{ synced: number }>("/whatsapp-flows/sync"),
}

export const aiApi = {
  generateImage: (body: { prompt: string }) => http.post<{ url: string }>("/ai/generate-image", body),
  campaignCopy: (body: { prompt: string; tone?: string; language?: string }) => http.post<{ text: string }>("/ai/campaign-copy", body),
  complianceCheck: (body: { text: string; category?: string }) =>
    http.post<{ compliant: boolean; issues?: string[]; suggestion?: string }>("/ai/compliance-check", body),
  generateFlow: (body: { prompt: string }) => http.post<{ nodes: BotNode[]; edges: BotEdge[] }>("/ai/generate-flow", body),
  knowledge: () => http.get<{ content: string; updated_at?: string }>("/ai/agent/knowledge"),
  saveKnowledge: (body: { content: string }) => http.put("/ai/agent/knowledge", body),
  deleteKnowledge: () => http.delete("/ai/agent/knowledge"),
  ask: (body: { question: string }) => http.post<{ answer: string }>("/ai/agent/ask", body),
  triggerConversation: (body: { conversation_id: string }) => http.post("/ai/agent/trigger-conversation", body),
  suggestReply: (body: { conversation_id: string }) => http.post<{ reply: string }>("/ai/agent/suggest-reply", body),
}
