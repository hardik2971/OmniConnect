import axios, { AxiosError, type AxiosRequestConfig } from "axios"
import { env } from "@/lib/env"
import { clearAuthCookies, getToken } from "@/lib/auth-token"
import type { ApiEnvelope, ListParams, Paginated } from "@/types/api"

/** Error thrown for every non-2xx response, carrying the envelope message and
 *  422 field errors so forms can map them onto inputs. */
export class ApiError extends Error {
  status: number
  errors?: Record<string, string[]>
  /** The envelope's `data` on an error (e.g. plan gates: { code, feature, required_plan }). */
  data?: unknown
  constructor(message: string, status: number, errors?: Record<string, string[]>, data?: unknown) {
    super(message)
    this.name = "ApiError"
    this.status = status
    this.errors = errors
    this.data = data
  }
}

const PUBLIC_PATHS = ["/signin", "/signup", "/forgot-password", "/accept-invite", "/auth", "/pay", "/book", "/unsubscribe"]

let onUnauthorized: (() => void) | null = null
/** The auth store registers its reset here (avoids an import cycle). */
export function registerUnauthorizedHandler(fn: () => void) {
  onUnauthorized = fn
}

export const client = axios.create({
  baseURL: env.apiUrl,
  headers: { Accept: "application/json" },
  timeout: 60_000,
})

client.interceptors.request.use((config) => {
  const token = getToken()
  if (token) config.headers.set("Authorization", `Bearer ${token}`)
  return config
})

client.interceptors.response.use(
  (res) => res,
  (error: AxiosError<ApiEnvelope<unknown>>) => {
    const status = error.response?.status ?? 0
    const body = error.response?.data
    if (status === 401 && typeof window !== "undefined") {
      const onPublic = PUBLIC_PATHS.some((p) => window.location.pathname.startsWith(p))
      if (!onPublic) {
        clearAuthCookies()
        onUnauthorized?.()
        const next = encodeURIComponent(window.location.pathname + window.location.search)
        // Hard navigation (absolute URL) so every in-memory cache is dropped with the session.
        window.location.assign(new URL(`/signin?next=${next}`, window.location.origin).href)
      }
    }
    const message =
      (body && typeof body === "object" && "message" in body && body.message) ||
      (status === 0 ? "Can't reach the OmniConnect API. Check your connection and try again." : error.message)
    const data = body && typeof body === "object" && "data" in body ? (body as { data?: unknown }).data : undefined
    return Promise.reject(new ApiError(String(message), status, body?.errors, data))
  },
)

type Params = ListParams | Record<string, unknown> | undefined

function clean(params: Params) {
  if (!params) return undefined
  const out: Record<string, unknown> = {}
  for (const [k, v] of Object.entries(params)) {
    if (v === undefined || v === null || v === "") continue
    out[k] = v
  }
  return out
}

function unwrap<T>(body: ApiEnvelope<T> | T): T {
  if (body && typeof body === "object" && "success" in (body as object) && "data" in (body as object)) {
    return (body as ApiEnvelope<T>).data
  }
  return body as T
}

export const http = {
  async get<T>(url: string, params?: Params, config?: AxiosRequestConfig): Promise<T> {
    const res = await client.get<ApiEnvelope<T>>(url, { ...config, params: clean(params) })
    return unwrap(res.data)
  },

  /** Paginated list: `{ data: [...], pagination }`. Tolerates an un-paginated array. */
  async list<T>(url: string, params?: Params): Promise<Paginated<T>> {
    const res = await client.get<ApiEnvelope<T[] | { items: T[] }>>(url, { params: clean(params) })
    const body = res.data
    const raw = unwrap(body) as T[] | { items?: T[]; data?: T[] }
    const items = Array.isArray(raw) ? raw : (raw?.items ?? raw?.data ?? [])
    const p = body?.pagination
    return {
      items,
      pagination: p ?? {
        page: Number(params?.page ?? 1),
        per_page: Number(params?.per_page ?? items.length),
        total: items.length,
        total_pages: 1,
      },
    }
  },

  async post<T>(url: string, body?: unknown, config?: AxiosRequestConfig): Promise<T> {
    const res = await client.post<ApiEnvelope<T>>(url, body, config)
    return unwrap(res.data)
  },
  async put<T>(url: string, body?: unknown): Promise<T> {
    const res = await client.put<ApiEnvelope<T>>(url, body)
    return unwrap(res.data)
  },
  async patch<T>(url: string, body?: unknown): Promise<T> {
    const res = await client.patch<ApiEnvelope<T>>(url, body)
    return unwrap(res.data)
  },
  async delete<T = unknown>(url: string, body?: unknown): Promise<T> {
    const res = await client.delete<ApiEnvelope<T>>(url, { data: body })
    return unwrap(res.data)
  },
  async upload<T>(url: string, form: FormData): Promise<T> {
    const res = await client.post<ApiEnvelope<T>>(url, form, { headers: { "Content-Type": "multipart/form-data" } })
    return unwrap(res.data)
  },
  async blob(url: string, params?: Params, method: "get" | "post" = "get", body?: unknown): Promise<Blob> {
    const res =
      method === "get"
        ? await client.get(url, { params: clean(params), responseType: "blob" })
        : await client.post(url, body, { params: clean(params), responseType: "blob" })
    return res.data as Blob
  },
}

export function errorMessage(err: unknown, fallback = "Something went wrong. Try again."): string {
  if (err instanceof ApiError) return err.message || fallback
  if (err instanceof Error) return err.message || fallback
  return fallback
}
