"use client"

import { useState } from "react"
import { MoreHorizontal, Pencil, Plus, Trash2 } from "lucide-react"
import { Button } from "@/components/ui/button"
import { Menu, type MenuItem } from "@/components/ui/menu"
import { DataTable, type Column } from "@/components/shared/data-table"
import { PageHeader } from "@/components/shared/page-header"
import { ResourceFormDialog, type FieldDef } from "@/components/shared/resource-form"
import { confirm } from "@/components/shared/confirm"
import { useList } from "@/hooks/use-list"
import { useMutate } from "@/hooks/use-mutate"
import type { ListParams, Paginated } from "@/types/api"

type Values = Record<string, unknown>

export interface CrudResource<T> {
  list: (params?: ListParams) => Promise<Paginated<T>>
  create?: (body: never) => Promise<unknown>
  update?: (id: string, body: never) => Promise<unknown>
  remove?: (id: string) => Promise<unknown>
}

export interface CrudSectionProps<T extends { id: string }> {
  queryKey: readonly unknown[]
  api: CrudResource<T>
  columns: Column<T>[]
  fields?: FieldDef[]
  /** Other fields for a row that may only be changed in part. */
  editFields?: (row: T) => FieldDef[]
  /** Hides Delete for rows that can't be deleted here. */
  canDelete?: (row: T) => boolean
  /** Shows rows as a grid of cards; `actions` is the row's menu. */
  card?: (row: T, actions: React.ReactNode) => React.ReactNode
  entity: string
  /** Map form values → request body. */
  toBody?: (v: Values) => Values
  /** Map a row → initial form values. */
  toForm?: (row: T) => Values
  rowActions?: (row: T) => MenuItem[]
  toolbar?: React.ReactNode
  filters?: Record<string, string | number | boolean | undefined>
  empty?: { title: string; description?: string }
  onRowClick?: (row: T) => void
  searchable?: boolean
  canWrite?: boolean
  createLabel?: string
  formSize?: "sm" | "md" | "lg"
}

/** A searchable, paginated table with create/edit dialog and delete, for any REST resource. */
export function CrudSection<T extends { id: string }>({
  queryKey,
  api,
  columns,
  fields,
  editFields,
  canDelete,
  card,
  entity,
  toBody = (v) => v,
  toForm = (r) => r as unknown as Values,
  rowActions,
  toolbar,
  filters,
  empty,
  onRowClick,
  searchable = true,
  canWrite = true,
  createLabel,
  formSize,
}: CrudSectionProps<T>) {
  const list = useList<T>(queryKey, (p) => api.list(p), { filters })
  const [editing, setEditing] = useState<T | null>(null)
  const [creating, setCreating] = useState(false)
  const lower = entity.toLowerCase()

  const create = useMutate((v: Values) => api.create!(toBody(v) as never), { success: `${entity} created`, invalidate: [queryKey] })
  const update = useMutate((v: { id: string; body: Values }) => api.update!(v.id, toBody(v.body) as never), {
    success: `${entity} saved`,
    invalidate: [queryKey],
  })
  const remove = useMutate((id: string) => api.remove!(id), { success: `${entity} deleted`, invalidate: [queryKey] })

  const hasMenu = canWrite && (api.update || api.remove || rowActions)
  const actions = (row: T) => (
    <div onClick={(e) => e.stopPropagation()}>
      <Menu
        portal
        trigger={(p) => (
          <Button variant="ghost" size="icon-sm" aria-label={`Actions for ${lower}`} {...p}>
            <MoreHorizontal />
          </Button>
        )}
        items={[
          ...(rowActions?.(row) ?? []),
          { label: "Edit", icon: <Pencil />, onSelect: () => setEditing(row), hidden: !api.update || !fields },
          {
            label: "Delete",
            icon: <Trash2 />,
            danger: true,
            hidden: !api.remove || canDelete?.(row) === false,
            onSelect: async () => {
              if (await confirm({ title: `Delete this ${lower}?`, danger: true, confirmLabel: "Delete" })) remove.mutate(row.id)
            },
          },
        ]}
      />
    </div>
  )
  const cols: Column<T>[] = hasMenu ? [...columns, { key: "__actions", header: <span className="sr-only">Actions</span>, className: "w-12 text-right", cell: actions }] : columns

  return (
    <>
      <DataTable<T>
        columns={cols}
        rows={list.items}
        rowKey={(r) => r.id}
        loading={list.isLoading}
        fetching={list.isFetching}
        error={list.error}
        onRetry={() => list.refetch()}
        pagination={list.pagination}
        onPageChange={list.setPage}
        search={searchable ? list.search : undefined}
        onSearch={searchable ? list.setSearch : undefined}
        searchPlaceholder={`Search ${lower}s`}
        sort={list.sort}
        onSortChange={list.setSort}
        onRowClick={onRowClick}
        renderCard={card ? (row) => card(row, hasMenu ? actions(row) : null) : undefined}
        toolbar={
          <>
            {toolbar}
            {canWrite && api.create && fields && (
              <Button size="sm" onClick={() => setCreating(true)}>
                <Plus /> {createLabel ?? `New ${lower}`}
              </Button>
            )}
          </>
        }
        empty={{
          title: empty?.title ?? `No ${lower}s yet`,
          description: empty?.description,
          action:
            canWrite && api.create && fields ? (
              <Button size="sm" onClick={() => setCreating(true)}>
                <Plus /> {createLabel ?? `New ${lower}`}
              </Button>
            ) : undefined,
        }}
      />
      {fields && (
        <>
          <ResourceFormDialog
            open={creating}
            onClose={() => setCreating(false)}
            title={createLabel ?? `New ${lower}`}
            fields={fields}
            size={formSize}
            onSubmit={(v) => create.mutateAsync(v)}
            submitLabel="Create"
          />
          <ResourceFormDialog
            open={!!editing}
            onClose={() => setEditing(null)}
            title={`Edit ${lower}`}
            fields={editing && editFields ? editFields(editing) : fields}
            size={formSize}
            initial={editing ? toForm(editing) : null}
            onSubmit={(v) => update.mutateAsync({ id: editing!.id, body: v })}
          />
        </>
      )}
    </>
  )
}

export function CrudPage<T extends { id: string }>({
  title,
  description,
  headerActions,
  ...props
}: CrudSectionProps<T> & { title: string; description?: string; headerActions?: React.ReactNode }) {
  return (
    <>
      <PageHeader title={title} description={description} actions={headerActions} />
      <CrudSection<T> {...props} />
    </>
  )
}
