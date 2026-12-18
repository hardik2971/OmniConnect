"use client"

import { useState } from "react"
import Link from "next/link"
import { ExternalLink, MessagesSquare } from "lucide-react"
import { leadsApi } from "@/api/leads.api"
import { Badge } from "@/components/ui/badge"
import { buttonClass } from "@/components/ui/button"
import { DataTable } from "@/components/shared/data-table"
import { DateFilter } from "@/components/shared/date-filter"
import { ExportButton } from "@/components/shared/export-button"
import { PageHeader } from "@/components/shared/page-header"
import { ContactsNav } from "@/components/contacts/contacts-nav"
import { useList } from "@/hooks/use-list"
import { formatDate } from "@/lib/utils"
import type { AdLead } from "@/types/models"
import { T, useT } from "@/lib/i18n"

export function LeadsView() {
  const [dates, setDates] = useState({ from: "", to: "" })
  const t = useT()
  const filters = { from: dates.from || undefined, to: dates.to || undefined }
  const list = useList<AdLead>(["leads"], (p) => leadsApi.list(p), { filters })
  const filtered = !!list.search || !!dates.from || !!dates.to
  return (
    <>
      <PageHeader title="Ad leads" description="People who messaged you after tapping a Facebook or Instagram ad or post with a WhatsApp button, or filled in the form of a lead ad.">
        <ContactsNav />
      </PageHeader>
      <DataTable<AdLead>
        rows={list.items}
        rowKey={(l) => l.id}
        loading={list.isLoading}
        fetching={list.isFetching}
        error={list.error}
        onRetry={() => list.refetch()}
        pagination={list.pagination}
        onPageChange={list.setPage}
        search={list.search}
        onSearch={list.setSearch}
        searchPlaceholder="Search name, number or ad"
        toolbar={
          <>
            <DateFilter {...dates} onChange={(from, to) => setDates({ from, to })} />
            <ExportButton filename="ad-leads" fetcher={() => leadsApi.export({ ...filters, search: list.search || undefined })} />
          </>
        }
        empty={{
          title: filtered ? "No leads match" : "No ad leads yet",
          description: filtered ? "Try other dates or another word." : "Run a click-to-WhatsApp ad in Meta Ads Manager. Everyone who messages you from it is listed here.",
        }}
        columns={[
          {
            key: "contact",
            header: "Contact",
            cell: (l) => (
              <span>
                {l.contact_id ? (
                  <Link href={`/contacts/details?id=${l.contact_id}`} className="block font-medium hover:underline">
                    {l.contact_name ?? t("Unknown")}
                  </Link>
                ) : (
                  <span className="block font-medium">{l.contact_name ?? t("Unknown")}</span>
                )}
                <span className="block text-xs text-muted">{[l.contact_phone, l.email].filter(Boolean).join(" · ")}</span>
              </span>
            ),
          },
          {
            key: "ad",
            header: "Ad",
            cell: (l) => (
              <span className="block max-w-sm">
                <span className="flex items-center gap-2">
                  <span className="truncate">{l.headline ?? t("No headline")}</span>
                  {l.source_url && (
                    <a href={l.source_url} target="_blank" rel="noreferrer" aria-label={t("Open the ad")} className="text-muted hover:text-fg">
                      <ExternalLink className="size-3.5" />
                    </a>
                  )}
                </span>
                {l.body && <span className="block truncate text-xs text-muted">{l.body}</span>}
                {!!l.answers?.length && (
                  <span className="block truncate text-xs text-muted">
                    {l.answers
                      .filter((a) => !["full_name", "email", "phone_number"].includes(a.name))
                      .map((a) => `${a.name.replace(/_/g, " ")}: ${a.values.join(", ")}`)
                      .join(" · ")}
                  </span>
                )}
              </span>
            ),
          },
          {
            key: "source",
            header: "Source",
            hideOnMobile: true,
            cell: (l) => (
              <span>
                <Badge tone={l.source_type === "ad" ? "accent" : l.source_type === "form" ? "success" : "info"}>{t(l.source_type === "ad" ? "Ad" : l.source_type === "form" ? "Form" : "Post")}</Badge>
                {l.source_id && <span className="mt-0.5 block text-xs text-muted tabular-nums">{l.source_id}</span>}
              </span>
            ),
          },
          { key: "at", header: "Date", hideOnMobile: true, cell: (l) => <span className="text-muted">{formatDate(l.referred_at, true)}</span> },
          {
            key: "actions",
            header: <span className="sr-only"><T>Actions</T></span>,
            className: "text-right",
            cell: (l) =>
              l.conversation_id ? (
                <Link href={`/inbox?c=${l.conversation_id}`} aria-label={t("Open chat with {name}", { name: l.contact_name ?? t("contact") })} className={buttonClass("ghost", "icon-sm")}>
                  <MessagesSquare />
                </Link>
              ) : null,
          },
        ]}
      />
    </>
  )
}
