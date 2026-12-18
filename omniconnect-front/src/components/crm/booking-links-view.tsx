"use client"

import { useMemo } from "react"
import { useQuery } from "@tanstack/react-query"
import { ExternalLink } from "lucide-react"
import Link from "next/link"
import { schedulingLinksApi, staffApi, type SchedulingLinkBody } from "@/api/crm.api"
import { Badge } from "@/components/ui/badge"
import { CopyButton } from "@/components/shared/copy-button"
import { CrudSection } from "@/components/shared/crud-page"
import { PageHeader } from "@/components/shared/page-header"
import type { FieldDef } from "@/components/shared/resource-form"
import { CalendarNav } from "@/components/crm/calendar-view"
import { TintDot } from "@/components/crm/crm-shared"
import { canAccess } from "@/lib/rbac"
import { formatNumber } from "@/lib/utils"
import { useT } from "@/lib/i18n"
import { useRoles } from "@/store/auth-store"
import type { SchedulingLink } from "@/types/crm"

/** Empty optional numbers go back to the API's defaults. */
const toBody = (v: Record<string, unknown>): SchedulingLinkBody & Record<string, unknown> => ({
  ...v,
  buffer_minutes: Number(v.buffer_minutes ?? 0),
  min_notice_minutes: Math.round(Number(v.notice_hours ?? 0) * 60),
  max_days_ahead: Number(v.max_days_ahead ?? 60),
  notice_hours: undefined,
})

export function BookingLinksView() {
  const canWrite = canAccess(useRoles(), "settings")
  const t = useT()
  const people = useQuery({ queryKey: ["staff", "all"], queryFn: () => staffApi.list({ per_page: 100 }) })
  const staff = people.data?.items
  const fields = useMemo<FieldDef[]>(
    () => [
      { name: "name", label: "Service name", required: true, full: true, max: 255, placeholder: "Product demo" },
      { name: "description", label: "Description", type: "textarea", max: 1000, hint: "Shown on the booking page." },
      { name: "duration_minutes", label: "Length (minutes)", type: "number", required: true, min: 5, max: 480, defaultValue: 30 },
      { name: "buffer_minutes", label: "Break afterwards (minutes)", type: "number", min: 0, max: 240, defaultValue: 0 },
      { name: "notice_hours", label: "Minimum notice (hours)", type: "number", min: 0, max: 720, defaultValue: 2, hint: "How soon before the start someone can still book." },
      { name: "max_days_ahead", label: "Bookable up to (days ahead)", type: "number", min: 1, max: 365, defaultValue: 60 },
      { name: "staff_ids", label: "Staff", type: "multiselect", required: true, options: (staff ?? []).map((s) => ({ value: s.id, label: s.name })), hint: staff?.length === 0 ? "Add a staff member first." : undefined },
      { name: "is_active", label: "Accept bookings", type: "switch", defaultValue: true },
    ],
    [staff],
  )
  return (
    <>
      <PageHeader title="Booking links" description="Pages where customers pick a free time themselves. Share the link in chat, or on your website.">
        <CalendarNav />
      </PageHeader>
      <CrudSection<SchedulingLink>
        queryKey={["scheduling-links"]}
        api={schedulingLinksApi}
        entity="Booking link"
        canWrite={canWrite}
        fields={fields}
        formSize="lg"
        toBody={toBody}
        toForm={(l) => ({ ...l, notice_hours: l.min_notice_minutes / 60, staff_ids: l.staff.map((s) => s.id) })}
        empty={{
          title: "No booking links yet",
          description:
            staff?.length === 0 && canWrite ? (
              "Add a staff member first, then create a link for what they offer."
            ) : (
              "Create one for each service customers can book."
            ),
        }}
        columns={[
          {
            key: "name",
            header: "Service",
            sortable: true,
            cell: (l) => (
              <span>
                <span className="block font-medium">{l.name}</span>
                <span className="block text-xs text-muted">
                  {t("{n} minutes", { n: l.duration_minutes })}
                  {l.buffer_minutes ? `, ${t("{n} minute break", { n: l.buffer_minutes })}` : ""}
                </span>
              </span>
            ),
          },
          {
            key: "staff",
            header: "Staff",
            hideOnMobile: true,
            cell: (l) => (
              <span className="flex flex-wrap gap-x-3 gap-y-1">
                {l.staff.map((s) => (
                  <span key={s.id} className="inline-flex items-center gap-1.5">
                    <TintDot color={s.color} /> {s.name}
                  </span>
                ))}
                {l.staff.length === 0 && <span className="text-danger">{t("Nobody, so no times are offered")}</span>}
              </span>
            ),
          },
          { key: "count", header: "Appointments", hideOnMobile: true, cell: (l) => <span className="tabular-nums">{formatNumber(l.appointments_count)}</span> },
          { key: "status", header: "Status", cell: (l) => <Badge tone={l.is_active ? "success" : "neutral"}>{l.is_active ? t("Live") : t("Off")}</Badge> },
          {
            key: "link",
            header: "Link",
            cell: (l) => (
              <span className="flex items-center gap-1" onClick={(e) => e.stopPropagation()}>
                <CopyButton value={l.url} label="Copy" />
                <Link href={`/book?l=${l.slug}`} target="_blank" aria-label={t("Open the booking page for {name}", { name: l.name })} className="rounded-md p-2 text-muted hover:bg-surface-2 hover:text-fg">
                  <ExternalLink className="size-4" />
                </Link>
              </span>
            ),
          },
        ]}
      />
    </>
  )
}
