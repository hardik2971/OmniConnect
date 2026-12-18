"use client"

import { useState } from "react"
import { useRouter, useSearchParams } from "next/navigation"
import { keepPreviousData, useQuery } from "@tanstack/react-query"
import { CircleDollarSign, Plus, Settings2, Target, TrendingUp, Trophy } from "lucide-react"
import { dealsApi, pipelinesApi } from "@/api/crm.api"
import { usersApi } from "@/api/settings.api"
import { Badge, StatusBadge } from "@/components/ui/badge"
import { Button } from "@/components/ui/button"
import { Input, Select } from "@/components/ui/input"
import { Skeleton } from "@/components/ui/skeleton"
import { Tabs } from "@/components/ui/tabs"
import { DataTable } from "@/components/shared/data-table"
import { PageHeader } from "@/components/shared/page-header"
import { ResourceFormDialog, type FieldDef } from "@/components/shared/resource-form"
import { StatCard } from "@/components/shared/stat-card"
import { ErrorState } from "@/components/shared/states"
import { TintDot } from "@/components/crm/crm-shared"
import { DealDialog } from "@/components/crm/deal-dialog"
import { PipelineBoard } from "@/components/crm/pipeline-board"
import { PipelineSettings } from "@/components/crm/pipeline-settings"
import { useDebounce } from "@/hooks/use-debounce"
import { useList } from "@/hooks/use-list"
import { useMutate } from "@/hooks/use-mutate"
import { canAccess } from "@/lib/rbac"
import { formatCurrency, formatDate, formatNumber } from "@/lib/utils"
import { useRoles } from "@/store/auth-store"
import type { Deal, Pipeline } from "@/types/crm"
import { useT } from "@/lib/i18n"

const NEW_PIPELINE: FieldDef[] = [{ name: "name", label: "Pipeline name", required: true, max: 100, placeholder: "Renewals", hint: "It starts with a standard set of stages you can change." }]

type View = "board" | "table"

export function PipelinesView() {
  const router = useRouter()
  const params = useSearchParams()
  const canSetUp = canAccess(useRoles(), "contacts")
  const t = useT()
  const pipelines = useQuery({ queryKey: ["pipelines"], queryFn: pipelinesApi.list })
  const [creating, setCreating] = useState(false)
  const create = useMutate((name: string) => pipelinesApi.create({ name }), {
    success: "Pipeline created",
    invalidate: [["pipelines"]],
    onSuccess: (p) => router.replace(`/pipelines?id=${p.id}`),
  })
  const list = pipelines.data ?? []
  const current = list.find((p) => p.id === params.get("id")) ?? list.find((p) => p.is_default) ?? list[0]

  if (pipelines.error) return <ErrorState error={pipelines.error} onRetry={() => pipelines.refetch()} />
  return (
    <>
      <PageHeader
        title="Pipelines"
        description="Follow every deal from first chat to payment."
        actions={
          current && (
            <>
              <Select aria-label={t("Pipeline")} value={current.id} onChange={(e) => router.replace(`/pipelines?id=${e.target.value}`)} className="w-52">
                {list.map((p) => (
                  <option key={p.id} value={p.id}>
                    {p.name}
                  </option>
                ))}
              </Select>
              {canSetUp && (
                <Button variant="outline" onClick={() => setCreating(true)}>
                  <Plus /> New pipeline
                </Button>
              )}
            </>
          )
        }
      />
      {current ? <PipelineWorkspace key={current.id} pipeline={current} canSetUp={canSetUp} onDeleted={() => router.replace("/pipelines")} /> : <Skeleton className="h-96 rounded-[var(--radius-lg)]" />}
      <ResourceFormDialog open={creating} onClose={() => setCreating(false)} title="New pipeline" size="sm" fields={NEW_PIPELINE} submitLabel="Create" onSubmit={(v) => create.mutateAsync(String(v.name))} />
    </>
  )
}

function PipelineWorkspace({ pipeline, canSetUp, onDeleted }: { pipeline: Pipeline; canSetUp: boolean; onDeleted: () => void }) {
  const [view, setView] = useState<View>("board")
  const [search, setSearch] = useState("")
  const [status, setStatus] = useState("")
  const [priority, setPriority] = useState("")
  const [owner, setOwner] = useState("")
  const [settings, setSettings] = useState(false)
  const t = useT()
  const [editing, setEditing] = useState<{ deal?: Deal; stageId?: string } | null>(null)
  const users = useQuery({ queryKey: ["users", "names"], queryFn: usersApi.names })
  const stats = useQuery({ queryKey: ["pipeline-stats", pipeline.id], queryFn: () => pipelinesApi.stats(pipeline.id) })
  const filters = { search: useDebounce(search.trim(), 300) || undefined, status: status || undefined, priority: priority || undefined, owner_id: owner || undefined }
  const boardKey = ["pipeline-board", pipeline.id, filters]
  const board = useQuery({ queryKey: boardKey, queryFn: () => pipelinesApi.board(pipeline.id, filters), enabled: view === "board", placeholderData: keepPreviousData })
  const s = stats.data
  const currency = s?.currency ?? board.data?.currency ?? "INR"
  const money = (n: number) => formatCurrency(n, currency)
  // Card figures: whole amounts, so large pipelines fit on a phone.
  const total = (n: number) => money(Math.round(n)).replace(/\.00$/, "")

  return (
    <>
      <div className="mb-5 grid grid-cols-2 gap-3 xl:grid-cols-4">
        <StatCard label="Open deals" value={s?.open_value} format={total} loading={stats.isLoading} icon={<CircleDollarSign />} hint={s ? t("{n} open, average {amount}", { n: formatNumber(s.open_count), amount: money(s.average_open_value) }) : undefined} />
        <StatCard label="Weighted forecast" value={s?.weighted_forecast} format={total} loading={stats.isLoading} tone="info" icon={<TrendingUp />} hint="Value times chance of winning" />
        <StatCard label="Won" value={s?.won_value} format={total} loading={stats.isLoading} tone="accent" icon={<Trophy />} hint={s ? t(s.won_count === 1 ? "{n} deal" : "{n} deals", { n: formatNumber(s.won_count) }) : undefined} />
        <StatCard
          label="Win rate"
          value={s?.win_rate ?? 0}
          format={(n) => (s && s.win_rate === null ? "—" : `${n.toFixed(1)}%`)}
          loading={stats.isLoading}
          tone="warning"
          icon={<Target />}
          hint={s ? (s.win_rate === null ? "No closed deals yet" : t("{won} won, {lost} lost", { won: formatNumber(s.won_count), lost: formatNumber(s.lost_count) })) : undefined}
        />
      </div>
      <div className="mb-4 flex flex-wrap items-center gap-2">
        <Tabs<View> size="sm" value={view} onChange={setView} items={[{ value: "board", label: "Board" }, { value: "table", label: "Table" }]} />
        <Input value={search} onChange={(e) => setSearch(e.target.value)} placeholder="Search deals or contacts" aria-label={t("Search deals")} className="h-9 w-full sm:w-56" />
        <Select aria-label={t("Status")} value={status} onChange={(e) => setStatus(e.target.value)} className="h-9 w-32">
          <option value="">Any status</option>
          <option value="open">Open</option>
          <option value="won">Won</option>
          <option value="lost">Lost</option>
        </Select>
        <Select aria-label={t("Priority")} value={priority} onChange={(e) => setPriority(e.target.value)} className="h-9 w-32">
          <option value="">Any priority</option>
          <option value="high">High</option>
          <option value="medium">Medium</option>
          <option value="low">Low</option>
        </Select>
        <Select aria-label={t("Owner")} value={owner} onChange={(e) => setOwner(e.target.value)} className="h-9 w-40">
          <option value="">Any owner</option>
          <option value="none">Unassigned</option>
          {users.data?.map((u) => (
            <option key={u.id} value={u.id}>
              {u.name}
            </option>
          ))}
        </Select>
        <div className="ml-auto flex gap-2">
          {canSetUp && (
            <Button variant="outline" size="sm" onClick={() => setSettings(true)}>
              <Settings2 /> Stages
            </Button>
          )}
          <Button size="sm" onClick={() => setEditing({})}>
            <Plus /> New deal
          </Button>
        </div>
      </div>

      {view === "table" ? (
        <DealsTable key={JSON.stringify(filters)} pipelineId={pipeline.id} filters={filters} currency={currency} onOpen={(deal) => setEditing({ deal })} />
      ) : board.error ? (
        <ErrorState error={board.error} onRetry={() => board.refetch()} />
      ) : board.data ? (
        <PipelineBoard board={board.data} queryKey={boardKey} onOpen={(deal) => setEditing({ deal })} onAdd={(stageId) => setEditing({ stageId })} />
      ) : (
        <div className="flex gap-3 overflow-hidden">
          {pipeline.stages.map((st) => (
            <Skeleton key={st.id} className="h-80 w-[280px] shrink-0 rounded-[var(--radius-lg)]" />
          ))}
        </div>
      )}

      {settings && <PipelineSettings key={pipeline.id} pipeline={pipeline} onClose={() => setSettings(false)} onDeleted={onDeleted} />}
      {editing && <DealDialog key={editing.deal?.id ?? "new"} deal={editing.deal} stageId={editing.stageId} stages={pipeline.stages} currency={currency} onClose={() => setEditing(null)} />}
    </>
  )
}

function DealsTable({ pipelineId, filters, currency, onOpen }: { pipelineId: string; filters: Record<string, string | undefined>; currency: string; onOpen: (d: Deal) => void }) {
  const t = useT()
  const list = useList<Deal>(["deals", pipelineId], (p) => dealsApi.list({ ...p, ...filters }), { filters: { pipeline_id: pipelineId, ...filters } })
  return (
    <DataTable<Deal>
      rows={list.items}
      rowKey={(d) => d.id}
      loading={list.isLoading}
      fetching={list.isFetching}
      error={list.error}
      onRetry={() => list.refetch()}
      pagination={list.pagination}
      onPageChange={list.setPage}
      sort={list.sort}
      onSortChange={list.setSort}
      onRowClick={onOpen}
      empty={{ title: "No deals match", description: "Change the filters, or add a deal." }}
      columns={[
        {
          key: "title",
          header: "Deal",
          sortable: true,
          cell: (d) => (
            <span className="block min-w-0">
              <span className="block truncate font-medium">{d.title}</span>
              {d.contact_name && <span className="block truncate text-xs text-muted">{d.contact_name}</span>}
            </span>
          ),
        },
        {
          key: "stage",
          header: "Stage",
          cell: (d) => (
            <span className="inline-flex items-center gap-2">
              <TintDot color={d.stage_color} /> {d.stage_name}
            </span>
          ),
        },
        { key: "value", header: "Value", sortable: true, cell: (d) => <span className="tabular-nums">{formatCurrency(d.value, currency)}</span> },
        { key: "status", header: "Status", hideOnMobile: true, cell: (d) => (d.status === "open" ? <StatusBadge status="open" /> : <Badge tone={d.status === "won" ? "success" : "danger"}>{d.status === "won" ? t("Won") : t("Lost")}</Badge>) },
        { key: "owner", header: "Owner", hideOnMobile: true, cell: (d) => d.owner_name ?? <span className="text-muted">{t("Unassigned")}</span> },
        {
          key: "expected_close_date",
          header: "Expected close",
          sortable: true,
          hideOnMobile: true,
          cell: (d) => <span className={d.is_overdue ? "text-danger" : "text-muted"}>{d.expected_close_date ? formatDate(`${d.expected_close_date}T12:00:00`) : "—"}</span>,
        },
      ]}
    />
  )
}
