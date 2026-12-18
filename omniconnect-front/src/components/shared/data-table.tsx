"use client"

import { motion } from "framer-motion"
import { ArrowDown, ArrowUp, ChevronLeft, ChevronRight, Search } from "lucide-react"
import { Button } from "@/components/ui/button"
import { Input } from "@/components/ui/input"
import { Checkbox } from "@/components/ui/switch"
import { Skeleton } from "@/components/ui/skeleton"
import { EmptyState, ErrorState } from "@/components/shared/states"
import { useT, useTn } from "@/lib/i18n"
import { cn, formatNumber } from "@/lib/utils"
import type { Pagination } from "@/types/api"

export interface Column<T> {
  key: string
  header: React.ReactNode
  cell: (row: T) => React.ReactNode
  className?: string
  sortable?: boolean
  hideOnMobile?: boolean
}

/** Row-menu columns stay pinned to the right edge on phones so they are
 *  reachable without scrolling the table sideways. */
const isActionCol = (key: string) => key === "__actions" || key === "actions"
const stickyAction = "max-md:sticky max-md:right-0 max-md:z-[1] max-md:bg-surface max-md:shadow-[-1px_0_0_var(--border)] max-md:w-14 max-md:px-2 max-md:text-right"

export interface DataTableProps<T> {
  columns: Column<T>[]
  rows: T[]
  rowKey: (row: T) => string
  loading?: boolean
  error?: unknown
  onRetry?: () => void
  pagination?: Pagination
  onPageChange?: (page: number) => void
  search?: string
  onSearch?: (s: string) => void
  searchPlaceholder?: string
  toolbar?: React.ReactNode
  empty?: { title: string; description?: React.ReactNode; action?: React.ReactNode; icon?: React.ReactNode }
  onRowClick?: (row: T) => void
  selectable?: boolean
  selected?: string[]
  onSelectedChange?: (ids: string[]) => void
  bulkActions?: React.ReactNode
  sort?: { sort?: string; order?: "asc" | "desc" }
  onSortChange?: (s: { sort?: string; order?: "asc" | "desc" }) => void
  className?: string
  fetching?: boolean
  /** Shows the rows as a grid of these cards instead of a table. */
  renderCard?: (row: T) => React.ReactNode
}

export function DataTable<T>({
  columns,
  rows,
  rowKey,
  loading,
  error,
  onRetry,
  pagination,
  onPageChange,
  search,
  onSearch,
  searchPlaceholder = "Search",
  toolbar,
  empty,
  onRowClick,
  selectable,
  selected = [],
  onSelectedChange,
  bulkActions,
  sort,
  onSortChange,
  className,
  fetching,
  renderCard,
}: DataTableProps<T>) {
  const t = useT()
  const tn = useTn()
  const allIds = rows.map(rowKey)
  const allSelected = allIds.length > 0 && allIds.every((id) => selected.includes(id))
  const showToolbar = onSearch || toolbar
  // Few columns left on a phone: fit the screen instead of scrolling sideways.
  const fitsPhone = columns.filter((c) => !c.hideOnMobile && !isActionCol(c.key)).length <= 3

  return (
    <div className={cn("overflow-hidden rounded-[var(--radius-lg)] border border-border bg-surface shadow-soft", className)}>
      {showToolbar && (
        <div className="flex flex-col gap-3 border-b border-border p-3 sm:flex-row sm:flex-wrap sm:items-center sm:justify-between">
          {onSearch ? (
            <div className="w-full sm:max-w-xs">
              <Input
                icon={<Search />}
                value={search ?? ""}
                onChange={(e) => onSearch(e.target.value)}
                placeholder={searchPlaceholder}
                aria-label={searchPlaceholder}
                className="h-9"
              />
            </div>
          ) : (
            <span />
          )}
          <div className="flex flex-wrap items-center gap-2">
            {selectable && selected.length > 0 && (
              <div className="flex items-center gap-2 rounded-lg bg-primary-soft px-2.5 py-1 text-[13px] text-primary-strong">
                {t("{count} selected", { count: selected.length })} {bulkActions}
              </div>
            )}
            {toolbar}
          </div>
        </div>
      )}

      {error ? (
        <ErrorState error={error} onRetry={onRetry} />
      ) : (
        <div className={cn("scrollbar-thin relative overflow-x-auto transition-opacity", fetching && !loading && "opacity-70")}>
          {renderCard ? (
            (loading || rows.length > 0) && (
              <ul className="grid grid-cols-2 gap-3 p-3 sm:grid-cols-3 sm:gap-4 sm:p-4 xl:grid-cols-4 2xl:grid-cols-5">
                {loading
                  ? Array.from({ length: 8 }).map((_, i) => (
                      <li key={i}>
                        <Skeleton className="aspect-[3/4] w-full rounded-xl" />
                      </li>
                    ))
                  : rows.map((row) => (
                      <li key={rowKey(row)} className="min-w-0">
                        {renderCard(row)}
                      </li>
                    ))}
              </ul>
            )
          ) : (
          <table className={cn("w-full text-sm", fitsPhone ? "max-md:table-fixed md:min-w-[640px]" : "min-w-[640px]")}>
            <thead>
              <tr className="border-b border-border bg-surface-2/50 text-left">
                {selectable && (
                  <th className="w-10 px-4 py-2.5 max-md:w-12 max-md:px-3">
                    <Checkbox
                      label="Select all"
                      checked={allSelected}
                      indeterminate={!allSelected && selected.length > 0}
                      onCheckedChange={(v) => onSelectedChange?.(v ? allIds : [])}
                    />
                  </th>
                )}
                {columns.map((c) => {
                  const active = sort?.sort === c.key
                  return (
                    <th
                      key={c.key}
                      className={cn("px-4 py-2.5 text-xs font-medium text-muted max-md:px-3", c.hideOnMobile && "hidden md:table-cell", isActionCol(c.key) && stickyAction, isActionCol(c.key) && "max-md:bg-surface-2", c.className)}
                    >
                      {c.sortable && onSortChange ? (
                        <button
                          className="relative inline-flex items-center gap-1 before:absolute before:-inset-x-2 before:-inset-y-3 before:content-[''] hover:text-fg"
                          onClick={() => onSortChange({ sort: c.key, order: active && sort?.order === "asc" ? "desc" : "asc" })}
                        >
                          {tn(c.header)}
                          {active && (sort?.order === "asc" ? <ArrowUp className="size-3" /> : <ArrowDown className="size-3" />)}
                        </button>
                      ) : (
                        tn(c.header)
                      )}
                    </th>
                  )
                })}
              </tr>
            </thead>
            <tbody>
              {loading
                ? Array.from({ length: 6 }).map((_, i) => (
                    <tr key={i} className="border-b border-border last:border-0">
                      {selectable && <td className="px-4 py-3.5 max-md:px-3" />}
                      {columns.map((c) => (
                        <td key={c.key} className={cn("px-4 py-3.5", c.hideOnMobile && "hidden md:table-cell", isActionCol(c.key) && stickyAction)}>
                          <Skeleton className="h-3.5 w-[70%]" />
                        </td>
                      ))}
                    </tr>
                  ))
                : rows.map((row, i) => {
                    const id = rowKey(row)
                    const isSel = selected.includes(id)
                    return (
                      <motion.tr
                        key={id}
                        initial={{ opacity: 0, y: 4 }}
                        animate={{ opacity: 1, y: 0 }}
                        transition={{ delay: Math.min(i * 0.025, 0.3), duration: 0.25 }}
                        onClick={onRowClick ? () => onRowClick(row) : undefined}
                        className={cn(
                          "border-b border-border transition-colors last:border-0",
                          onRowClick && "cursor-pointer",
                          isSel ? "bg-primary-soft/40" : "hover:bg-surface-2/60",
                        )}
                      >
                        {selectable && (
                          <td
                            className="cursor-pointer px-4 py-3 max-md:px-3"
                            onClick={(e) => {
                              e.stopPropagation()
                              // The whole cell is the tap target, not just the 16px box.
                              if (e.target === e.currentTarget) onSelectedChange?.(isSel ? selected.filter((s) => s !== id) : [...selected, id])
                            }}
                          >
                            <Checkbox
                              label={t("Select row")}
                              checked={isSel}
                              onCheckedChange={(v) => onSelectedChange?.(v ? [...selected, id] : selected.filter((s) => s !== id))}
                            />
                          </td>
                        )}
                        {columns.map((c) => (
                          <td key={c.key} className={cn("px-4 py-3 align-middle max-md:px-3", c.hideOnMobile && "hidden md:table-cell", isActionCol(c.key) && stickyAction, c.className)}>
                            {c.cell(row)}
                          </td>
                        ))}
                      </motion.tr>
                    )
                  })}
            </tbody>
          </table>
          )}
          {!loading && rows.length === 0 && (
            <EmptyState
              title={empty?.title ?? (search ? "No matches" : "Nothing here yet")}
              description={search ? t("Nothing matches “{search}”. Try a different search.", { search }) : empty?.description}
              action={search ? undefined : empty?.action}
              icon={empty?.icon}
            />
          )}
        </div>
      )}

      {pagination && pagination.total_pages > 1 && !error && (
        <div className="flex items-center justify-between gap-3 border-t border-border px-4 py-2.5 text-[13px] text-muted">
          <span className="tabular-nums">
            {t("Page {page} of {pages} ({total} total)", { page: pagination.page, pages: pagination.total_pages, total: formatNumber(pagination.total) })}
          </span>
          <div className="flex gap-1">
            <Button
              variant="outline"
              size="icon-sm"
              aria-label="Previous page"
              disabled={pagination.page <= 1}
              onClick={() => onPageChange?.(pagination.page - 1)}
            >
              <ChevronLeft />
            </Button>
            <Button
              variant="outline"
              size="icon-sm"
              aria-label="Next page"
              disabled={pagination.page >= pagination.total_pages}
              onClick={() => onPageChange?.(pagination.page + 1)}
            >
              <ChevronRight />
            </Button>
          </div>
        </div>
      )}
    </div>
  )
}
