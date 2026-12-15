"use client"

import { useState } from "react"
import { keepPreviousData, useQuery } from "@tanstack/react-query"
import { useDebounce } from "@/hooks/use-debounce"
import type { ListParams, Paginated } from "@/types/api"

/** Paginated + searchable + filterable list state wired to react-query. */
export function useList<T>(
  key: readonly unknown[],
  fetcher: (params: ListParams) => Promise<Paginated<T>>,
  opts: { perPage?: number; filters?: Record<string, string | number | boolean | undefined>; enabled?: boolean; pollWhile?: (rows: T[]) => boolean } = {},
) {
  const [page, setPage] = useState(1)
  const [search, setSearchRaw] = useState("")
  const [sort, setSort] = useState<{ sort?: string; order?: "asc" | "desc" }>({})
  const debounced = useDebounce(search, 300)
  // A changed filter starts again at the first page: the new list may not have this many.
  const filterKey = JSON.stringify(opts.filters ?? {})
  const [lastFilters, setLastFilters] = useState(filterKey)
  if (lastFilters !== filterKey) {
    setLastFilters(filterKey)
    setPage(1)
  }
  const perPage = opts.perPage ?? 20
  const params: ListParams = { page, per_page: perPage, search: debounced || undefined, ...sort, ...opts.filters }
  const query = useQuery({
    queryKey: [...key, params],
    queryFn: () => fetcher(params),
    placeholderData: keepPreviousData,
    refetchInterval: (q) => (opts.pollWhile?.(q.state.data?.items ?? []) ? 3000 : false),
    enabled: opts.enabled ?? true,
  })
  return {
    ...query,
    items: query.data?.items ?? [],
    pagination: query.data?.pagination,
    page,
    setPage,
    search,
    setSearch: (s: string) => {
      setSearchRaw(s)
      setPage(1)
    },
    sort,
    setSort,
  }
}
