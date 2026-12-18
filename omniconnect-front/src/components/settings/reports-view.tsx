"use client"

import { Badge, StatusBadge } from "@/components/ui/badge"
import { CrudSection } from "@/components/shared/crud-page"
import { PageHeader } from "@/components/shared/page-header"
import { accountReportSchedulesApi, type ReportSchedule } from "@/api/settings.api"
import { browserTimezone, canonicalTimezone, timezoneOptions } from "@/lib/timezones"
import { formatDate, humanize } from "@/lib/utils"
import { useAuthStore } from "@/store/auth-store"
import { useT, type Translate } from "@/lib/i18n"

const WEEKDAYS = ["monday", "tuesday", "wednesday", "thursday", "friday", "saturday", "sunday"]
const REPEAT_LABEL: Record<string, string> = { day: "Every day", week: "Every week", month: "Every month (1st)" }

function when(r: ReportSchedule, t: Translate) {
  const at = r.send_time ?? "09:00"
  if (r.repeat_every === "week") return t("Every {day} at {time}", { day: t(humanize(r.report_day ?? "monday")), time: at })
  if (r.repeat_every === "month") return t("1st of the month at {time}", { time: at })
  return t("Daily at {time}", { time: at })
}

export function ReportsView() {
  const t = useT()
  const businessTz = canonicalTimezone(useAuthStore((s) => s.business?.timezone)) ?? browserTimezone()
  return (
    <>
      <PageHeader
        title="Scheduled reports"
        description="Email a summary of your account (conversations, messages, contacts and campaigns) to the people who need it."
      />
      <CrudSection<ReportSchedule>
        queryKey={["account-report-schedules"]}
        api={accountReportSchedulesApi}
        entity="Schedule"
        searchable={false}
        formSize="lg"
        toForm={(r) => ({ ...r, recipients: r.recipients ?? [], report_day: r.report_day ?? "monday", timezone: r.timezone ?? businessTz })}
        toBody={(v) => ({
          repeat_every: v.repeat_every,
          report_day: v.repeat_every === "week" ? (v.report_day ?? "monday") : null,
          send_time: String(v.send_time ?? "09:00").slice(0, 5),
          timezone: v.timezone || null,
          recipients: v.recipients,
          is_active: Boolean(v.is_active),
        })}
        fields={[
          {
            name: "repeat_every",
            label: "Send",
            type: "select",
            required: true,
            defaultValue: "week",
            options: [
              { value: "day", label: "Every day (covers yesterday)" },
              { value: "week", label: "Every week (covers the last 7 days)" },
              { value: "month", label: "Every month on the 1st (covers last month)" },
            ],
          },
          {
            name: "report_day",
            label: "On",
            type: "select",
            defaultValue: "monday",
            options: WEEKDAYS.map((d) => ({ value: d, label: humanize(d) })),
            showWhen: (v) => v.repeat_every === "week",
          },
          { name: "send_time", label: "At", type: "time", required: true, defaultValue: "09:00" },
          { name: "timezone", label: "Timezone", type: "select", required: true, defaultValue: businessTz, options: timezoneOptions(businessTz) },
          { name: "recipients", label: "Recipients", type: "chips", required: true, placeholder: "name@company.com then Enter" },
          { name: "is_active", label: "Active", type: "switch", defaultValue: true },
        ]}
        columns={[
          { key: "repeat_every", header: "Frequency", cell: (r) => <Badge tone="primary">{t(REPEAT_LABEL[r.repeat_every] ?? humanize(r.repeat_every))}</Badge> },
          { key: "when", header: "Sends", cell: (r) => <span>{when(r, t)}</span> },
          { key: "timezone", header: "Timezone", hideOnMobile: true, cell: (r) => <span className="text-muted">{r.timezone ?? businessTz}</span> },
          { key: "recipients", header: "Recipients", hideOnMobile: true, cell: (r) => <span className="text-muted">{(r.recipients ?? []).join(", ")}</span> },
          {
            key: "next",
            header: "Next send",
            hideOnMobile: true,
            cell: (r) => <span className="text-muted">{r.is_active !== false && r.next_sent_at ? formatDate(r.next_sent_at, true) : "—"}</span>,
          },
          { key: "is_active", header: "Status", cell: (r) => <StatusBadge status={r.is_active === false ? "paused" : "active"} /> },
        ]}
        empty={{ title: "No scheduled reports", description: "Set one up to get account numbers in your inbox automatically. One per frequency (and per weekday for weekly)." }}
      />
    </>
  )
}
