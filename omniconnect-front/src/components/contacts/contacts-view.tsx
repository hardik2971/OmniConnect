"use client"

import { useState } from "react"
import Link from "next/link"
import { usePathname, useRouter, useSearchParams } from "next/navigation"
import { useQuery } from "@tanstack/react-query"
import { Download, Plus, Trash2, Upload } from "lucide-react"
import { toast } from "sonner"
import { contactsApi, tagsApi } from "@/api/contacts.api"
import { Avatar } from "@/components/ui/avatar"
import { Badge } from "@/components/ui/badge"
import { Button, buttonClass } from "@/components/ui/button"
import { Select } from "@/components/ui/input"
import { DataTable } from "@/components/shared/data-table"
import { PageHeader } from "@/components/shared/page-header"
import { confirm } from "@/components/shared/confirm"
import { ContactsNav } from "@/components/contacts/contacts-nav"
import { ContactDrawer } from "@/components/contacts/contact-drawer"
import { ContactFormDialog } from "@/components/contacts/contact-form"
import { useList } from "@/hooks/use-list"
import { useMutate } from "@/hooks/use-mutate"
import { errorMessage } from "@/lib/http"
import { contactPhone } from "@/lib/phone"
import { downloadBlob, timeAgo } from "@/lib/utils"
import type { Contact } from "@/types/models"

export function ContactsView() {
  const router = useRouter()
  const pathname = usePathname()
  const params = useSearchParams()
  const openId = params.get("id")
  const [tag, setTag] = useState("")
  const [campaign, setCampaign] = useState("")
  const [selected, setSelected] = useState<string[]>([])
  const [creating, setCreating] = useState(false)
  const [exporting, setExporting] = useState(false)

  const list = useList<Contact>(["contacts"], (p) => contactsApi.list(p), { filters: { tag: tag || undefined, allow_campaign: campaign || undefined } })
  const tags = useQuery({ queryKey: ["tags", "names"], queryFn: tagsApi.names })
  const create = useMutate(contactsApi.create, { success: "Contact added", invalidate: [["contacts"]] })
  const bulkDelete = useMutate((ids: string[]) => contactsApi.bulkDelete(ids), {
    success: "Contacts deleted",
    invalidate: [["contacts"]],
    onSuccess: () => setSelected([]),
  })

  const setOpen = (id: string | null) => {
    const sp = new URLSearchParams(params.toString())
    if (id) sp.set("id", id)
    else sp.delete("id")
    router.replace(`${pathname}${sp.size ? `?${sp}` : ""}`, { scroll: false })
  }

  const exportCsv = async () => {
    setExporting(true)
    try {
      const blob = await contactsApi.export({ ids: selected.length ? selected : undefined, filters: { tag: tag || undefined, search: list.search || undefined } })
      downloadBlob(blob, `contacts-${new Date().toISOString().slice(0, 10)}.csv`)
    } catch (e) {
      toast.error(errorMessage(e))
    } finally {
      setExporting(false)
    }
  }

  return (
    <>
      <PageHeader
        title="Contacts"
        description="Everyone who can hear from you on WhatsApp."
        actions={
          <>
            <Link href="/contacts/import" className={buttonClass("outline")}>
              <Upload /> Import
            </Link>
            <Button onClick={() => setCreating(true)}>
              <Plus /> Add contact
            </Button>
          </>
        }
      >
        <ContactsNav />
      </PageHeader>

      <DataTable<Contact>
        rows={list.items}
        rowKey={(r) => r.id}
        loading={list.isLoading}
        fetching={list.isFetching}
        error={list.error}
        onRetry={() => list.refetch()}
        pagination={list.pagination}
        onPageChange={list.setPage}
        search={list.search}
        onSearch={list.setSearch}
        searchPlaceholder="Search name, number or email"
        sort={list.sort}
        onSortChange={list.setSort}
        selectable
        selected={selected}
        onSelectedChange={setSelected}
        onRowClick={(r) => setOpen(r.id)}
        bulkActions={
          <button
            className="ml-1 inline-flex items-center gap-1 font-medium text-danger hover:underline"
            onClick={async () => {
              if (await confirm({ title: `Delete ${selected.length} contacts?`, danger: true, confirmLabel: "Delete" })) bulkDelete.mutate(selected)
            }}
          >
            <Trash2 className="size-3.5" /> Delete
          </button>
        }
        toolbar={
          <>
            <Select value={tag} onChange={(e) => setTag(e.target.value)} className="h-9 w-36" aria-label="Filter by tag">
              <option value="">All tags</option>
              {(Array.isArray(tags.data) ? tags.data : []).map((t) => (
                <option key={t} value={t}>
                  {t}
                </option>
              ))}
            </Select>
            <Select value={campaign} onChange={(e) => setCampaign(e.target.value)} className="h-9 w-44" aria-label="Campaign consent">
              <option value="">Any consent</option>
              <option value="true">Can receive campaigns</option>
              <option value="false">Opted out</option>
            </Select>
            <Button variant="outline" size="sm" loading={exporting} onClick={exportCsv}>
              <Download /> Export
            </Button>
          </>
        }
        empty={{
          title: "No contacts yet",
          description: "Import a spreadsheet or add people one at a time. Everyone who messages you is added automatically.",
          action: (
            <Link href="/contacts/import" className={buttonClass("primary", "sm")}>
              <Upload /> Import contacts
            </Link>
          ),
        }}
        columns={[
          {
            key: "name",
            header: "Name",
            sortable: true,
            cell: (r) => (
              <span className="flex items-center gap-3">
                <Avatar name={r.name} size={32} />
                <span className="min-w-0">
                  <span className="block truncate font-medium">{r.name}</span>
                  <span className="block text-xs text-muted">{r.email}</span>
                </span>
              </span>
            ),
          },
          { key: "phone", header: "WhatsApp number", cell: (r) => <span className="tabular-nums">{contactPhone(r)}</span> },
          {
            key: "tags",
            header: "Tags",
            hideOnMobile: true,
            cell: (r) => (
              <span className="flex flex-wrap gap-1">
                {(r.tags ?? []).slice(0, 3).map((t) => (
                  <Badge key={t} tone="accent">
                    {t}
                  </Badge>
                ))}
                {(r.tags?.length ?? 0) > 3 && <Badge>+{(r.tags?.length ?? 0) - 3}</Badge>}
              </span>
            ),
          },
          { key: "source", header: "Source", hideOnMobile: true, cell: (r) => <span className="text-muted">{r.source || "—"}</span> },
          {
            key: "allow_campaign",
            header: "Campaigns",
            hideOnMobile: true,
            cell: (r) => (r.allow_campaign === false ? <Badge tone="warning">Opted out</Badge> : <Badge tone="success">Subscribed</Badge>),
          },
          { key: "created_at", header: "Added", sortable: true, hideOnMobile: true, cell: (r) => <span className="text-muted">{timeAgo(r.created_at)}</span> },
        ]}
      />
      <ContactDrawer id={openId} onClose={() => setOpen(null)} />
      <ContactFormDialog open={creating} onClose={() => setCreating(false)} onSubmit={(b) => create.mutateAsync(b)} />
    </>
  )
}
