"use client"

import { Ban } from "lucide-react"
import { Badge } from "@/components/ui/badge"
import { Button } from "@/components/ui/button"
import { CrudSection } from "@/components/shared/crud-page"
import { DataTable } from "@/components/shared/data-table"
import { PageHeader } from "@/components/shared/page-header"
import { confirm } from "@/components/shared/confirm"
import { cannedResponsesApi } from "@/api/inbox.api"
import { blockedContactsApi, contactSourcesApi, tagsApi } from "@/api/contacts.api"
import { useList } from "@/hooks/use-list"
import { useMutate } from "@/hooks/use-mutate"
import { formatDate, formatNumber, hueFor } from "@/lib/utils"
import type { CannedResponse, Tag } from "@/types/models"

export function CannedResponsesView() {
  return (
    <>
      <PageHeader title="Canned responses" description="Saved replies. Type / followed by the shortcut in the inbox composer to insert one." />
      <CrudSection<CannedResponse>
        queryKey={["canned-responses"]}
        api={cannedResponsesApi}
        entity="Response"
        createLabel="New response"
        formSize="lg"
        fields={[
          { name: "title", label: "Title", required: true },
          { name: "shortcut", label: "Shortcut", placeholder: "thanks", hint: "Letters, numbers and dashes." },
          { name: "body", label: "Message", type: "textarea", required: true, hint: "Use {{name}} to insert the contact's name." },
        ]}
        columns={[
          { key: "title", header: "Title", sortable: true, cell: (r) => <span className="font-medium">{r.title}</span> },
          { key: "shortcut", header: "Shortcut", cell: (r) => (r.shortcut ? <code className="rounded bg-surface-2 px-1.5 py-0.5 text-xs">/{r.shortcut}</code> : <span className="text-muted">—</span>) },
          { key: "body", header: "Message", hideOnMobile: true, cell: (r) => <p className="line-clamp-2 max-w-md text-muted">{r.body}</p> },
        ]}
        empty={{ title: "No canned responses yet", description: "Save the answers your team types most often." }}
      />
    </>
  )
}

export function TagsView() {
  return (
    <>
      <PageHeader title="Tags" description="Label contacts and conversations to filter, segment and automate." />
      <CrudSection<Tag>
        queryKey={["tags"]}
        api={tagsApi}
        entity="Tag"
        fields={[
          { name: "name", label: "Name", required: true, max: 255 },
          { name: "color", label: "Colour", type: "color", defaultValue: "#0e9f7e" },
        ]}
        columns={[
          {
            key: "name",
            header: "Tag",
            sortable: true,
            cell: (t) => (
              <span
                className="inline-flex items-center gap-1.5 rounded-full px-2.5 py-0.5 text-[13px] font-medium"
                style={{ background: `color-mix(in oklab, ${t.color ?? `hsl(${hueFor(t.name)} 60% 45%)`} 16%, transparent)`, color: t.color ?? `hsl(${hueFor(t.name)} 50% 35%)` }}
              >
                <span className="size-1.5 rounded-full bg-current" />
                {t.name}
              </span>
            ),
          },
          { key: "usage_count", header: "Used on", cell: (t) => <span className="text-muted">{formatNumber(t.usage_count ?? 0)}</span> },
          { key: "created_at", header: "Created", hideOnMobile: true, cell: (t) => <span className="text-muted">{formatDate(t.created_at)}</span> },
        ]}
      />
    </>
  )
}

export function ContactSourcesView() {
  return (
    <>
      <PageHeader title="Contact sources" description="Track where contacts come from, like your website, a store or an event." />
      <CrudSection<{ id: string; name: string; created_at?: string }>
        queryKey={["contact-sources"]}
        api={contactSourcesApi}
        entity="Source"
        fields={[{ name: "name", label: "Name", required: true }]}
        columns={[
          { key: "name", header: "Source", sortable: true, cell: (s) => <span className="font-medium">{s.name}</span> },
          { key: "created_at", header: "Created", cell: (s) => <span className="text-muted">{formatDate(s.created_at)}</span> },
        ]}
      />
    </>
  )
}

export function BlockedContactsView() {
  const list = useList(["blocked-contacts"], blockedContactsApi.list)
  const unblock = useMutate((waId: string) => blockedContactsApi.unblock(waId), { success: "Contact unblocked", invalidate: [["blocked-contacts"]] })
  return (
    <>
      <PageHeader title="Blocked contacts" description="Blocked numbers can't message you, and are skipped by campaigns." />
      <DataTable
        rows={list.items}
        rowKey={(r) => r.wa_id}
        loading={list.isLoading}
        fetching={list.isFetching}
        error={list.error}
        onRetry={() => list.refetch()}
        pagination={list.pagination}
        onPageChange={list.setPage}
        search={list.search}
        onSearch={list.setSearch}
        searchPlaceholder="Search blocked numbers"
        empty={{ title: "No one is blocked", description: "Block a number from its conversation in the inbox.", icon: <Ban /> }}
        columns={[
          { key: "name", header: "Contact", cell: (r) => <span className="font-medium">{r.name || "Unknown"}</span> },
          { key: "wa_id", header: "WhatsApp number", cell: (r) => <Badge>+{r.wa_id}</Badge> },
          { key: "blocked_at", header: "Blocked", hideOnMobile: true, cell: (r) => <span className="text-muted">{formatDate(r.blocked_at, true)}</span> },
          {
            key: "act",
            header: <span className="sr-only">Actions</span>,
            className: "text-right",
            cell: (r) => (
              <Button
                size="sm"
                variant="outline"
                onClick={async () => {
                  if (await confirm({ title: `Unblock +${r.wa_id}?`, description: "They'll be able to message you again.", confirmLabel: "Unblock" })) unblock.mutate(r.wa_id)
                }}
              >
                Unblock
              </Button>
            ),
          },
        ]}
      />
    </>
  )
}
