"use client"

import { useState } from "react"
import { useRouter, useSearchParams } from "next/navigation"
import { keepPreviousData, useQuery } from "@tanstack/react-query"
import { ChevronLeft, ChevronRight, Plus } from "lucide-react"
import { appointmentsApi, staffApi } from "@/api/crm.api"
import { Badge } from "@/components/ui/badge"
import { Button } from "@/components/ui/button"
import { Select } from "@/components/ui/input"
import { Skeleton } from "@/components/ui/skeleton"
import { Tabs } from "@/components/ui/tabs"
import { DataTable } from "@/components/shared/data-table"
import { PageHeader } from "@/components/shared/page-header"
import { ErrorState } from "@/components/shared/states"
import { SubNav } from "@/components/shared/sub-nav"
import { AppointmentDialog, APPOINTMENT_STATUS } from "@/components/crm/appointment-dialog"
import { TintDot, tint, tintSoft } from "@/components/crm/crm-shared"
import { useList } from "@/hooks/use-list"
import { useWorkspaceZone } from "@/hooks/use-workspace-zone"
import { cn } from "@/lib/utils"
import { addDays, addMonths, dateIn, formatDay, formatTimeIn, monthGrid, startOfWeek } from "@/lib/zoned"
import type { Appointment } from "@/types/crm"
import { useT } from "@/lib/i18n"

type View = "month" | "week" | "list"
const PER_DAY = 3

export function CalendarNav() {
  return (
    <SubNav
      items={[
        { label: "Appointments", href: "/calendar" },
        { label: "Booking links", href: "/calendar/links" },
        { label: "Staff", href: "/calendar/staff" },
      ]}
    />
  )
}

function Entry({ a, zone, onOpen, full }: { a: Appointment; zone: string; onOpen: () => void; full?: boolean }) {
  const off = a.status === "cancelled" || a.status === "no_show"
  const t = useT()
  return (
    <button
      type="button"
      onClick={(e) => {
        e.stopPropagation()
        onOpen()
      }}
      title={`${formatTimeIn(a.starts_at, zone)} ${a.contact_name ?? ""}, ${t(APPOINTMENT_STATUS[a.status].label)}`}
      style={{ ...tintSoft(a.staff_color), borderLeftColor: tint(a.staff_color) }}
      className={cn("block w-full rounded-md border-l-[3px] px-1.5 py-1 text-left text-xs transition-[filter] hover:brightness-95 dark:hover:brightness-125", off && "line-through opacity-60")}
    >
      <span className="block truncate font-medium">
        <span className="tabular-nums">{formatTimeIn(a.starts_at, zone)}</span> {a.contact_name ?? t("Deleted contact")}
      </span>
      {full && (a.service_name || a.staff_name) && <span className="block truncate opacity-80">{[a.service_name, a.staff_name].filter(Boolean).join(", ")}</span>}
    </button>
  )
}

export function CalendarView() {
  const router = useRouter()
  const params = useSearchParams()
  const zone = useWorkspaceZone()
  const t = useT()
  const today = dateIn(new Date(), zone)
  const raw = params.get("date")
  const date = raw && /^\d{4}-\d{2}-\d{2}$/.test(raw) ? raw : today
  const [view, setView] = useState<View>("month")
  const [staff, setStaff] = useState("")
  const [status, setStatus] = useState("")
  const [dialog, setDialog] = useState<{ appointment?: Appointment; date?: string } | null>(null)
  const people = useQuery({ queryKey: ["staff", "all"], queryFn: () => staffApi.list({ per_page: 100 }) })

  const days = view === "month" ? monthGrid(date) : Array.from({ length: 7 }, (_, i) => addDays(startOfWeek(date), i))
  const range = { from: days[0], to: days[days.length - 1], staff_member_id: staff || undefined, status: status || undefined }
  const q = useQuery({
    queryKey: ["appointments", "range", range],
    queryFn: () => appointmentsApi.list({ ...range, order: "asc", per_page: 500 }),
    enabled: view !== "list",
    placeholderData: keepPreviousData,
  })
  const byDay = new Map<string, Appointment[]>()
  for (const a of q.data?.items ?? []) {
    const d = dateIn(a.starts_at, zone)
    byDay.set(d, [...(byDay.get(d) ?? []), a])
  }
  const go = (d: string) => router.replace(`/calendar?date=${d}`, { scroll: false })
  const step = (by: 1 | -1) => go(view === "month" ? addMonths(date, by) : addDays(date, by * 7))
  const heading =
    view === "month"
      ? formatDay(date, { month: "long", year: "numeric" })
      : t("{from} to {to}", { from: formatDay(days[0], { month: "short", day: "numeric" }), to: formatDay(days[6], { month: "short", day: "numeric", year: "numeric" }) })

  return (
    <>
      <PageHeader
        title="Calendar"
        description="Appointments your team books, and the ones customers book themselves."
        actions={
          <Button onClick={() => setDialog({ date: date < today ? today : date })}>
            <Plus /> New appointment
          </Button>
        }
      >
        <CalendarNav />
      </PageHeader>
      <div className="mb-4 flex flex-wrap items-center gap-2">
        <Tabs<View> size="sm" value={view} onChange={setView} items={[{ value: "month", label: "Month" }, { value: "week", label: "Week" }, { value: "list", label: "List" }]} />
        {view !== "list" && (
          <div className="flex items-center gap-1">
            <Button variant="outline" size="icon-sm" aria-label={view === "month" ? t("Previous month") : t("Previous week")} onClick={() => step(-1)}>
              <ChevronLeft />
            </Button>
            <Button variant="outline" size="sm" onClick={() => go(today)}>
              Today
            </Button>
            <Button variant="outline" size="icon-sm" aria-label={view === "month" ? t("Next month") : t("Next week")} onClick={() => step(1)}>
              <ChevronRight />
            </Button>
            <h2 className="ml-2 text-base font-semibold" aria-live="polite">
              {heading}
            </h2>
          </div>
        )}
        <div className="ml-auto flex flex-wrap gap-2">
          <Select aria-label={t("Staff")} value={staff} onChange={(e) => setStaff(e.target.value)} className="h-9 w-40">
            <option value="">All staff</option>
            {people.data?.items.map((s) => (
              <option key={s.id} value={s.id}>
                {s.name}
              </option>
            ))}
          </Select>
          <Select aria-label={t("Status")} value={status} onChange={(e) => setStatus(e.target.value)} className="h-9 w-36">
            <option value="">Any status</option>
            {Object.entries(APPOINTMENT_STATUS).map(([v, s]) => (
              <option key={v} value={v}>
                {s.label}
              </option>
            ))}
          </Select>
        </div>
      </div>

      {view === "list" ? (
        <AppointmentList key={`${staff}|${status}`} staff={staff} status={status} zone={zone} onOpen={(appointment) => setDialog({ appointment })} />
      ) : q.error ? (
        <ErrorState error={q.error} onRetry={() => q.refetch()} />
      ) : q.isLoading ? (
        <Skeleton className="h-[560px] rounded-[var(--radius-lg)]" />
      ) : (
        <div className="scrollbar-thin overflow-x-auto rounded-[var(--radius-lg)] border border-border bg-surface shadow-soft">
          <div className={cn("grid grid-cols-7", view === "week" ? "min-w-[840px]" : "min-w-[640px]")}>
            {days.slice(0, 7).map((d) => (
              <div key={d} className="border-b border-border bg-surface-2/50 px-2 py-2 text-xs font-medium text-muted">
                {formatDay(d, { weekday: "short" })}
              </div>
            ))}
            {days.map((d, i) => {
              const items = byDay.get(d) ?? []
              const shown = view === "week" ? items : items.slice(0, PER_DAY)
              const outside = view === "month" && d.slice(0, 7) !== date.slice(0, 7)
              return (
                <div
                  key={d}
                  className={cn("group flex flex-col gap-1 border-border p-1.5", view === "week" ? "min-h-[420px]" : "min-h-[112px]", i % 7 !== 6 && "border-r", i < days.length - 7 && "border-b", outside && "bg-surface-2/30")}
                >
                  <div className="flex items-center justify-between">
                    <span className={cn("flex size-6 items-center justify-center rounded-full text-xs tabular-nums", d === today ? "bg-primary font-semibold text-primary-fg" : outside ? "text-muted/60" : "text-muted")}>
                      {Number(d.slice(8))}
                    </span>
                    {d >= today && (
                      <button
                        type="button"
                        aria-label={t("Book on {date}", { date: formatDay(d, { month: "long", day: "numeric" }) })}
                        onClick={() => setDialog({ date: d })}
                        className="rounded-md p-1 text-muted opacity-0 transition-opacity hover:bg-surface-2 hover:text-fg focus-visible:opacity-100 group-hover:opacity-100 pointer-coarse:opacity-100"
                      >
                        <Plus className="size-3.5" />
                      </button>
                    )}
                  </div>
                  {shown.map((a) => (
                    <Entry key={a.id} a={a} zone={zone} full={view === "week"} onOpen={() => setDialog({ appointment: a })} />
                  ))}
                  {items.length > shown.length && (
                    <button
                      type="button"
                      className="px-1.5 text-left text-xs font-medium text-primary hover:underline"
                      onClick={() => {
                        go(d)
                        setView("week")
                      }}
                    >
                      {t("{n} more", { n: items.length - shown.length })}
                    </button>
                  )}
                </div>
              )
            })}
          </div>
        </div>
      )}
      {(q.data?.pagination.total ?? 0) > 500 && view !== "list" && <p className="mt-2 text-sm text-muted">{t("Only the first 500 appointments are shown. Choose a staff member or the week view.")}</p>}
      {dialog && <AppointmentDialog key={dialog.appointment?.id ?? dialog.date ?? "new"} {...dialog} zone={zone} onClose={() => setDialog(null)} />}
    </>
  )
}

function AppointmentList({ staff, status, zone, onOpen }: { staff: string; status: string; zone: string; onOpen: (a: Appointment) => void }) {
  const t = useT()
  const list = useList<Appointment>(["appointments", "list"], (p) => appointmentsApi.list(p), { filters: { staff_member_id: staff || undefined, status: status || undefined } })
  return (
    <DataTable<Appointment>
      rows={list.items}
      rowKey={(a) => a.id}
      loading={list.isLoading}
      fetching={list.isFetching}
      error={list.error}
      onRetry={() => list.refetch()}
      pagination={list.pagination}
      onPageChange={list.setPage}
      search={list.search}
      onSearch={list.setSearch}
      searchPlaceholder="Search by contact"
      onRowClick={onOpen}
      empty={{ title: "No appointments yet", description: "Book one here, or share a booking link with your customers." }}
      columns={[
        {
          key: "when",
          header: "When",
          cell: (a) => (
            <span>
              <span className="block font-medium">{formatDay(dateIn(a.starts_at, zone), { weekday: "short", month: "short", day: "numeric", year: "numeric" })}</span>
              <span className="block text-xs tabular-nums text-muted">
                {t("{from} to {to}", { from: formatTimeIn(a.starts_at, zone), to: formatTimeIn(a.ends_at, zone) })}
              </span>
            </span>
          ),
        },
        {
          key: "contact",
          header: "Contact",
          cell: (a) => (
            <span>
              <span className="block">{a.contact_name ?? t("Deleted contact")}</span>
              <span className="block text-xs text-muted">{a.contact_phone}</span>
            </span>
          ),
        },
        { key: "service", header: "Service", hideOnMobile: true, cell: (a) => a.service_name ?? <span className="text-muted">—</span> },
        {
          key: "staff",
          header: "Staff",
          hideOnMobile: true,
          cell: (a) =>
            a.staff_name ? (
              <span className="inline-flex items-center gap-2">
                <TintDot color={a.staff_color} /> {a.staff_name}
              </span>
            ) : (
              <span className="text-muted">—</span>
            ),
        },
        { key: "status", header: "Status", cell: (a) => <Badge tone={APPOINTMENT_STATUS[a.status].tone}>{t(APPOINTMENT_STATUS[a.status].label)}</Badge> },
      ]}
    />
  )
}
