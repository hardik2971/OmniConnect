import { http } from "@/lib/http"
import type { ListParams, Paginated } from "@/types/api"

/** Standard REST resource (`GET /`, `GET /:id`, `POST /`, `PATCH /:id`, `DELETE /:id`). */
export interface CrudApi<T, C = Partial<T>, U = Partial<T>> {
  base: string
  list: (params?: ListParams) => Promise<Paginated<T>>
  get: (id: string) => Promise<T>
  create: (body: C) => Promise<T>
  update: (id: string, body: U) => Promise<T>
  remove: (id: string) => Promise<unknown>
}

export function crud<T, C = Partial<T>, U = Partial<T>>(
  base: string,
  opts: { updateMethod?: "patch" | "put" } = {},
): CrudApi<T, C, U> {
  const method = opts.updateMethod ?? "patch"
  return {
    base,
    list: (params) => http.list<T>(base, params),
    get: (id) => http.get<T>(`${base}/${id}`),
    create: (body) => http.post<T>(base, body),
    update: (id, body) => (method === "put" ? http.put<T>(`${base}/${id}`, body) : http.patch<T>(`${base}/${id}`, body)),
    remove: (id) => http.delete(`${base}/${id}`),
  }
}
