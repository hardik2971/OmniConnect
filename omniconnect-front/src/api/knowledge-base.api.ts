import { http } from "@/lib/http"
import type { ListParams } from "@/types/api"
import type { KnowledgeBase, KnowledgeEntry } from "@/types/models"

export interface KnowledgeEntryBody {
  question?: string | null
  answer?: string
  category_id?: string | null
  is_active?: boolean
}

export const knowledgeBaseApi = {
  list: (params?: ListParams) => http.list<KnowledgeBase>("/knowledge-bases", params),
  get: (id: string) => http.get<KnowledgeBase>(`/knowledge-bases/${id}`),
  create: (body: { name: string; description?: string | null }) => http.post<KnowledgeBase>("/knowledge-bases", body),
  update: (id: string, body: { name?: string; description?: string | null }) => http.patch<KnowledgeBase>(`/knowledge-bases/${id}`, body),
  remove: (id: string) => http.delete(`/knowledge-bases/${id}`),
  addCategory: (id: string, body: { name: string }) =>
    http.post<{ id: string; name: string; knowledge_base_id: string }>(`/knowledge-bases/${id}/categories`, body),
  removeCategory: (categoryId: string) => http.delete(`/knowledge-bases/categories/${categoryId}`),
  entries: (id: string, params?: ListParams & { category_id?: string }) => http.list<KnowledgeEntry>(`/knowledge-bases/${id}/entries`, params),
  addEntry: (id: string, body: KnowledgeEntryBody & { question: string; answer: string }) =>
    http.post<KnowledgeEntry>(`/knowledge-bases/${id}/entries`, body),
  entriesFromMessages: (id: string, body: { conversation_id: string; message_ids?: string[]; category_id?: string | null }) =>
    http.post<KnowledgeEntry[]>(`/knowledge-bases/${id}/entries/from-messages`, body),
  updateEntry: (entryId: string, body: KnowledgeEntryBody) => http.patch<KnowledgeEntry>(`/knowledge-bases/entries/${entryId}`, body),
  removeEntry: (entryId: string) => http.delete(`/knowledge-bases/entries/${entryId}`),
}
