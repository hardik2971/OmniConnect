import { http } from "@/lib/http"
import { crud } from "@/api/crud"
import type { ListParams } from "@/types/api"
import type { AiBot, AiBotLog, KnowledgeChunk, KnowledgeMatch, KnowledgeSource } from "@/types/ai"

export type AiBotBody = Pick<AiBot, "name" | "description" | "instructions" | "temperature" | "knowledge_base_id" | "store_data_enabled" | "is_active" | "is_default">

export const aiChatbotsApi = {
  ...crud<AiBot, AiBotBody, Partial<AiBotBody>>("/ai/chatbots"),
  names: () => http.get<Pick<AiBot, "id" | "name" | "is_active" | "is_default">[]>("/ai/chatbots/names"),
  usage: (id: string) => http.get<{ rules: { id: string; name: string }[]; flows: { id: string; name: string }[]; open_chats: number }>(`/ai/chatbots/${id}/usage`),
  logs: (id: string, params?: ListParams & { status?: string }) => http.list<AiBotLog>(`/ai/chatbots/${id}/logs`, params),
}

export const knowledgeSourcesApi = {
  list: (kbId: string, params?: ListParams) => http.list<KnowledgeSource>(`/knowledge-bases/${kbId}/sources`, params),
  addFile: (kbId: string, file: File, name?: string) => {
    const form = new FormData()
    form.append("type", "file")
    form.append("file", file)
    if (name) form.append("name", name)
    return http.upload<KnowledgeSource>(`/knowledge-bases/${kbId}/sources`, form)
  },
  addLink: (kbId: string, body: { type: "url" | "google_sheet"; url: string; name?: string; sheet_name?: string }) => http.post<KnowledgeSource>(`/knowledge-bases/${kbId}/sources`, body),
  update: (id: string, body: { name?: string; is_active?: boolean }) => http.patch<KnowledgeSource>(`/knowledge-bases/sources/${id}`, body),
  reindex: (id: string) => http.post<KnowledgeSource>(`/knowledge-bases/sources/${id}/reindex`),
  remove: (id: string) => http.delete(`/knowledge-bases/sources/${id}`),
  chunks: (id: string, params?: ListParams) => http.list<KnowledgeChunk>(`/knowledge-bases/sources/${id}/chunks`, params),
  query: (kbId: string, body: { query: string; limit?: number }) => http.post<KnowledgeMatch[]>(`/knowledge-bases/${kbId}/query`, body),
}
