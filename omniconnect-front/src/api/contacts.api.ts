import { http } from "@/lib/http"
import { crud } from "@/api/crud"
import type { ListParams } from "@/types/api"
import type { AttributeKey, Contact, Segment, Tag } from "@/types/models"

export interface ContactBody {
  name: string
  country_code?: string
  contact_no: string
  email?: string | null
  source?: string | null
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
  /** `GET /tags/names` returns `[{id,name}]`; every picker works with plain tag names. */
  names: async (): Promise<string[]> => {
    const rows = await http.get<Array<string | { id: string; name: string }>>("/tags/names")
    return (Array.isArray(rows) ? rows : []).map((r) => (typeof r === "string" ? r : r?.name)).filter((n): n is string => !!n)
  },
  /** Tags with their ids, for APIs that take `tag_ids` (campaign audiences). */
  options: async (): Promise<{ id: string; name: string }[]> => {
    const rows = await http.get<Array<{ id: string; name: string }>>("/tags/names")
    return (Array.isArray(rows) ? rows : []).filter((r) => r && typeof r === "object" && typeof r.id === "string" && typeof r.name === "string")
  },
}

export const contactSourcesApi = crud<{ id: string; name: string; created_at?: string }>("/contact-sources")

/** Row of `GET /blocked-contacts` (numbers may be masked for agents without full access). */
export interface BlockedContact {
  id: string
  wa_id: string
  name?: string | null
  phone?: string
  blocked_at?: string
}

export const blockedContactsApi = {
  list: (params?: ListParams) => http.list<BlockedContact>("/blocked-contacts", params),
  /** Blocks a number; creates the contact when it doesn't exist yet. */
  block: (body: { country_code?: string; contact_no: string; name?: string }) => http.post<BlockedContact>("/blocked-contacts", body),
  unblock: (waId: string) => http.delete(`/blocked-contacts/${waId}`),
  unblockById: (contactId: string) => http.delete(`/blocked-contacts/${contactId}`),
}
