import { http } from "@/lib/http"
import type { ListParams } from "@/types/api"
import type { CatalogTemplate, MessageTemplate, TemplateComponent } from "@/types/models"

export interface TemplateBody {
  name: string
  language: string
  category: string
  components: TemplateComponent[]
  allow_category_change?: boolean
}

export const messageTemplatesApi = {
  names: () => http.get<{ id: string; name: string; language: string }[]>("/message-templates/names"),
  list: (params?: ListParams & { status?: string; category?: string; language?: string }) =>
    http.list<MessageTemplate>("/message-templates", params),
  get: (id: string) => http.get<MessageTemplate>(`/message-templates/${id}`),
  create: (body: TemplateBody) => http.post<MessageTemplate>("/message-templates", body),
  update: (id: string, body: Partial<TemplateBody>) => http.patch<MessageTemplate>(`/message-templates/${id}`, body),
  import: (body: { catalog_template_id: string; name?: string }) => http.post<MessageTemplate>("/message-templates/import", body),
  sync: () => http.post<{ synced: number }>("/message-templates/sync"),
  remove: (id: string) => http.delete(`/message-templates/${id}`),
}

export const templateCatalogApi = {
  industries: () => http.get<{ id: string; name: string }[] | string[]>("/template-catalog/industries"),
  list: (params?: ListParams & { industry?: string; category?: string }) => http.list<CatalogTemplate>("/template-catalog", params),
  get: (id: string) => http.get<CatalogTemplate>(`/template-catalog/${id}`),
}
