"use client"

import { Badge, StatusBadge } from "@/components/ui/badge"
import { CrudSection } from "@/components/shared/crud-page"
import { PageHeader } from "@/components/shared/page-header"
import { accountReportSchedulesApi, type ReportSchedule } from "@/api/settings.api"
import { humanize } from "@/lib/utils"

export function ReportsView() {
  return (
    <>
      <PageHeader title="Scheduled reports" description="Email a summary of your account to the people who need it." />
      <CrudSection<ReportSchedule>
        queryKey={["account-report-schedules"]}
        api={accountReportSchedulesApi}
        entity="Schedule"
        searchable={false}
        formSize="lg"
        toForm={(r) => ({ ...r, recipients: r.recipients ?? [] })}
        fields={[
          { name: "name", label: "Name", required: true, placeholder: "Weekly summary for leadership" },
          {
            name: "report",
            label: "Report",
            type: "select",
            required: true,
            options: [
              { value: "account_overview", label: "Account overview" },
              { value: "inbox", label: "Inbox performance" },
              { value: "campaigns", label: "Campaign results" },
              { value: "calls", label: "WhatsApp calls" },
            ],
          },
          {
            name: "frequency",
            label: "Frequency",
            type: "select",
            required: true,
            options: [
              { value: "daily", label: "Daily" },
              { value: "weekly", label: "Weekly (Mondays)" },
              { value: "monthly", label: "Monthly (1st)" },
            ],
          },
          { name: "is_active", label: "Active", type: "switch", defaultValue: true },
          { name: "recipients", label: "Recipients", type: "chips", required: true, placeholder: "name@company.com then Enter" },
        ]}
        columns={[
          { key: "name", header: "Schedule", cell: (r) => <span className="font-medium">{r.name ?? humanize(r.report)}</span> },
          { key: "report", header: "Report", cell: (r) => <Badge tone="primary">{humanize(r.report ?? "account_overview")}</Badge> },
          { key: "frequency", header: "Frequency", cell: (r) => humanize(r.frequency) },
          { key: "recipients", header: "Recipients", hideOnMobile: true, cell: (r) => <span className="text-muted">{(r.recipients ?? []).join(", ")}</span> },
          { key: "is_active", header: "Status", cell: (r) => <StatusBadge status={r.is_active === false ? "paused" : "active"} /> },
        ]}
        empty={{ title: "No scheduled reports", description: "Set one up to get account numbers in your inbox automatically." }}
      />
    </>
  )
}
