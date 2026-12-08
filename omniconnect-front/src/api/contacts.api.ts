import { http } from "@/lib/http"
import { crud } from "@/api/crud"
import type { ListParams } from "@/types/api"
import type { AttributeKey, Contact, Segment, Tag } from "@/types/models"

export interface ContactBody {
  name: string
  country_code?: string
  contact_no: string
  email?: string
  source?: string
  allow_campaign?: boolean
  tags?: string[]
  attributes?: { key: string; value: string }[]
}

const contactsCrud = crud<Contact, ContactBody, Partial<ContactBody>>("/contacts")

export const contactsApi = {
  ...contactsCrud,
  list: (params?: ListParams & { tag?: string; segment_id?: string; source?: string }) => contactsCrud.list(params),
  bulkDelete: (ids: string[]) => http.post("/contacts/bulk-delete", { ids }),
  importValidate: (body: { contacts: ContactBody[] }) =>
    http.post<{ valid: number; invalid: number; duplicates: number; errors?: { row: number; message: string }[] }>(
      "/contacts/import/validate",
      body,
    ),
  import: (body: { contacts: ContactBody[]; tags?: string[]; update_existing?: boolean }) =>
    http.post<{ created: number; updated: number; skipped: number }>("/contacts/import", body),
  export: (body: { ids?: string[]; filters?: Record<string, unknown> }) => http.blob("/contacts/export", undefined, "post", body),
}

export const segmentsApi = {
  ...crud<Segment>("/segments"),
  contacts: (id: string, params?: ListParams) => http.list<Contact>(`/segments/${id}/contacts`, params),
  preview: (body: { rules: unknown }) => http.post<{ count: number; sample?: Contact[] }>("/segments/preview", body),
  removeContact: (id: string, contactId: string) => http.delete(`/segments/${id}/contacts/${contactId}`),
  feedback: (body: Record<string, unknown>) => http.post("/segments/feedback", body),
}

export const attributeKeysApi = {
  ...crud<AttributeKey>("/attribute-keys"),
  names: () => http.get<string[]>("/attribute-keys/names"),
  bulk: (body: { names: string[] }) => http.post("/attribute-keys/bulk", body),
}

export const tagsApi = {
  ...crud<Tag>("/tags"),
  names: () => http.get<string[]>("/tags/names"),
}

export const contactSourcesApi = crud<{ id: string; name: string; created_at?: string }>("/contact-sources")

export const blockedContactsApi = {
  list: (params?: ListParams) => http.list<{ wa_id: string; name?: string; blocked_at?: string }>("/blocked-contacts", params),
  unblock: (waId: string) => http.delete(`/blocked-contacts/${waId}`),
}
