/** Envelope every OmniConnect API response is wrapped in (see the Laravel API, routes/api/). */
export interface ApiEnvelope<T> {
  success: boolean
  message: string
  data: T
  pagination?: Pagination
  errors?: Record<string, string[]>
}

export interface Pagination {
  page: number
  per_page: number
  total: number
  total_pages: number
  /** Lists paged by position (the inbox): pass it back as `cursor` for the next page; null on the last. */
  next_cursor?: string | null
}

export interface Paginated<T> {
  items: T[]
  pagination: Pagination
}

export interface ListParams {
  page?: number
  per_page?: number
  search?: string
  sort?: string
  order?: "asc" | "desc"
  [filter: string]: string | number | boolean | undefined | null
}

export type ID = string

export interface Timestamps {
  created_at: string
  updated_at?: string
}

/** Loose record for resources whose full shape is owned by the API. */
export type AnyRecord = Record<string, unknown>
