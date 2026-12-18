"use client"

import { useState } from "react"
import Link from "next/link"
import { useRouter } from "next/navigation"
import { Eye, MoreHorizontal, Pencil, Plus, RefreshCw, Send, SendHorizontal, Trash2 } from "lucide-react"
import { messageTemplatesApi } from "@/api/templates.api"
import { Button, buttonClass } from "@/components/ui/button"
import { Badge, StatusBadge } from "@/components/ui/badge"
import { Dialog } from "@/components/ui/dialog"
import { Field, Input, Select } from "@/components/ui/input"
import { Menu } from "@/components/ui/menu"
import { DataTable } from "@/components/shared/data-table"
import { PageHeader } from "@/components/shared/page-header"
import { confirm } from "@/components/shared/confirm"
import { CampaignsNav } from "@/components/campaigns/campaigns-nav"
import { WhatsAppPreview } from "@/components/templates/whatsapp-preview"
import { ConnectWhatsAppNotice, useWhatsAppConnected } from "@/components/templates/channel-notice"
import { useList } from "@/hooks/use-list"
import { useMutate } from "@/hooks/use-mutate"
import { T, useT } from "@/lib/i18n"
import { timeAgo } from "@/lib/utils"
import type { MessageTemplate } from "@/types/models"

/** Placeholder names in a text ({{1}}, {{first_name}}), first use order. */
function placeholders(text?: string): string[] {
  return [...new Set([...(text ?? "").matchAll(/\{\{\s*([a-zA-Z0-9_]+)\s*\}\}/g)].map((m) => m[1]))]
}

/** Sends an approved template to one number. Empty values use the template's sample values. */
function TestSendDialog({ template, onClose }: { template: MessageTemplate; onClose: () => void }) {
  const body = template.components.find((c) => c.type === "BODY")
  const names = placeholders(body?.text)
  const samples = ((body?.example as { body_text?: string[][] } | undefined)?.body_text?.[0] ?? []) as string[]
  const [phone, setPhone] = useState("")
  const t = useT()
  const [values, setValues] = useState<string[]>(names.map(() => ""))
  const send = useMutate(() => messageTemplatesApi.testSend(template.id, { phone: phone.trim(), variables: values.some((v) => v.trim()) ? { body: values.map((v, i) => v.trim() || samples[i] || "") } : undefined }), {
    success: (r) => t("Test message sent to {to}", { to: r.to }),
    onSuccess: onClose,
  })
  return (
    <Dialog open onClose={onClose} title="Test send" description={template.name}>
      <form
        className="space-y-4"
        onSubmit={(e) => {
          e.preventDefault()
          if (phone.trim()) send.mutate(undefined)
        }}
      >
        <Field label="Phone number" htmlFor="ts-phone" hint="With the country code. The number must be on WhatsApp." required>
          <Input id="ts-phone" type="tel" placeholder="+91 98765 43210" value={phone} onChange={(e) => setPhone(e.target.value)} data-autofocus />
        </Field>
        {names.map((n, i) => (
          <Field key={n} label={`{{${n}}}`} htmlFor={`ts-v-${i}`}>
            <Input id={`ts-v-${i}`} placeholder={samples[i] ?? ""} value={values[i]} onChange={(e) => setValues(values.map((v, j) => (j === i ? e.target.value : v)))} />
          </Field>
        ))}
        {names.length > 0 && <p className="text-xs text-muted"><T>Empty fields use the sample values from the template.</T></p>}
        <div className="flex justify-end gap-2">
          <Button variant="ghost" onClick={onClose}>
            Cancel
          </Button>
          <Button type="submit" loading={send.isPending} disabled={!phone.trim()}>
            <Send /> Send test
          </Button>
        </div>
      </form>
    </Dialog>
  )
}

export function YourTemplatesView() {
  const router = useRouter()
  const t = useT()
  const [status, setStatus] = useState("")
  const [category, setCategory] = useState("")
  const [preview, setPreview] = useState<MessageTemplate | null>(null)
  const [testing, setTesting] = useState<MessageTemplate | null>(null)
  const list = useList<MessageTemplate>(["templates"], (p) => messageTemplatesApi.list(p), {
    filters: { status: status || undefined, category: category || undefined },
  })
  const sync = useMutate(() => messageTemplatesApi.sync(), {
    success: (r) => t("Synced {count} templates from Meta", { count: r?.synced ?? 0 }),
    invalidate: [["templates"]],
  })
  const remove = useMutate((id: string) => messageTemplatesApi.remove(id), { success: "Template deleted", invalidate: [["templates"]] })
  const submit = useMutate((id: string) => messageTemplatesApi.update(id, { submit: true, allow_category_change: true }), {
    success: "Template submitted to Meta for review",
    invalidate: [["templates"]],
  })
  const connected = useWhatsAppConnected()

  return (
    <>
      <PageHeader
        title="Your templates"
        description="Drafts and templates you've submitted to Meta. Only approved ones can be used in campaigns."
        actions={
          <>
            <Button variant="outline" loading={sync.isPending} disabled={connected === false} onClick={() => sync.mutate(undefined)}>
              <RefreshCw /> Sync from Meta
            </Button>
            <Link href="/campaigns/templates/new" className={buttonClass("primary")}>
              <Plus /> <T>New template</T>
            </Link>
          </>
        }
      >
        <CampaignsNav />
      </PageHeader>
      {connected === false && <ConnectWhatsAppNotice className="mb-4" />}
      <DataTable<MessageTemplate>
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
        searchPlaceholder="Search templates"
        onRowClick={setPreview}
        toolbar={
          <>
            <Select value={status} onChange={(e) => setStatus(e.target.value)} className="h-9 w-36" aria-label={t("Status")}>
              <option value="">Any status</option>
              <option value="DRAFT">Draft</option>
              <option value="APPROVED">Approved</option>
              <option value="PENDING">Pending</option>
              <option value="REJECTED">Rejected</option>
              <option value="PAUSED">Paused</option>
            </Select>
            <Select value={category} onChange={(e) => setCategory(e.target.value)} className="h-9 w-40" aria-label={t("Category")}>
              <option value="">Any category</option>
              <option value="MARKETING">Marketing</option>
              <option value="UTILITY">Utility</option>
              <option value="AUTHENTICATION">Authentication</option>
            </Select>
          </>
        }
        empty={{
          title: "No templates yet",
          description: "Write one from scratch or start from the library. Meta usually reviews within minutes.",
          action: (
            <Link href="/campaigns/templates" className={buttonClass("primary", "sm")}>
              <T>Browse the library</T>
            </Link>
          ),
        }}
        columns={[
          {
            key: "name",
            header: "Template",
            cell: (r) => (
              <span>
                <span className="flex items-center gap-2 font-medium">
                  {r.name} {r.components.some((c) => c.type === "CAROUSEL") && <Badge><T>Carousel</T></Badge>}
                </span>
                <span className="block max-w-sm truncate text-xs text-muted">{r.components.find((c) => c.type === "BODY")?.text}</span>
              </span>
            ),
          },
          { key: "category", header: "Category", hideOnMobile: true, cell: (r) => <Badge tone="accent">{String(r.category).toLowerCase()}</Badge> },
          { key: "language", header: "Language", hideOnMobile: true, cell: (r) => <span className="text-muted">{r.language}</span> },
          {
            key: "status",
            header: "Status",
            cell: (r) => (
              <span title={r.rejected_reason ?? undefined}>
                <StatusBadge status={r.status} />
              </span>
            ),
          },
          { key: "created_at", header: "Created", hideOnMobile: true, cell: (r) => <span className="text-muted">{timeAgo(r.created_at)}</span> },
          {
            key: "__a",
            header: <span className="sr-only">Actions</span>,
            className: "w-12",
            cell: (r) => (
              <div onClick={(e) => e.stopPropagation()}>
                <Menu
                  trigger={(p) => (
                    <Button variant="ghost" size="icon-sm" aria-label="Template actions" {...p}>
                      <MoreHorizontal />
                    </Button>
                  )}
                  items={[
                    { label: "Preview", icon: <Eye />, onSelect: () => setPreview(r) },
                    { label: "Edit", icon: <Pencil />, onSelect: () => router.push(`/campaigns/templates/new?id=${r.id}`) },
                    { label: "Test send", icon: <SendHorizontal />, hidden: r.status !== "APPROVED" || connected !== true, onSelect: () => setTesting(r) },
                    {
                      label: "Submit for review",
                      icon: <Send />,
                      hidden: r.status !== "DRAFT" || !!r.meta_template_id || connected !== true,
                      onSelect: () => submit.mutate(r.id),
                    },
                    {
                      label: "Delete",
                      icon: <Trash2 />,
                      danger: true,
                      onSelect: async () => {
                        if (
                          await confirm({
                            title: t("Delete {name}?", { name: r.name }),
                            description: r.meta_template_id ? "It's also deleted from your WhatsApp Business account." : "This draft was never sent to Meta.",
                            danger: true,
                            confirmLabel: "Delete",
                          })
                        )
                          remove.mutate(r.id)
                      },
                    },
                  ]}
                />
              </div>
            ),
          },
        ]}
      />
      {testing && <TestSendDialog template={testing} onClose={() => setTesting(null)} />}
      <Dialog open={!!preview} onClose={() => setPreview(null)} title={preview?.name} size="sm">
        {preview && (
          <div className="space-y-3">
            {preview.rejected_reason && <p className="rounded-lg bg-danger-soft p-3 text-sm text-danger">{t("Rejected: {reason}", { reason: preview.rejected_reason })}</p>}
            <WhatsAppPreview components={preview.components} />
          </div>
        )}
      </Dialog>
    </>
  )
}
