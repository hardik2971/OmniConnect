"use client"

import { useState } from "react"
import Link from "next/link"
import { useRouter } from "next/navigation"
import { ClipboardList, Copy, ExternalLink, Eye, FlaskConical, Pencil, Plus, RefreshCw, Send } from "lucide-react"
import { toast } from "sonner"
import { whatsappFlowsApi } from "@/api/automations.api"
import { Button, buttonClass } from "@/components/ui/button"
import { Badge, StatusBadge } from "@/components/ui/badge"
import { CrudSection } from "@/components/shared/crud-page"
import { PageHeader } from "@/components/shared/page-header"
import { confirm } from "@/components/shared/confirm"
import { ResourceFormDialog, type FieldDef } from "@/components/shared/resource-form"
import { AutomationsNav } from "@/components/automations/automations-nav"
import { useMutate } from "@/hooks/use-mutate"
import { T, translate, useT } from "@/lib/i18n"
import { formatNumber, humanize, timeAgo } from "@/lib/utils"
import type { WhatsAppFlow } from "@/types/models"

const EDITOR = "/automations/whatsapp-flows/edit"

const TEST_FIELDS: FieldDef[] = [
  { name: "phone", label: "WhatsApp number", type: "tel", required: true, full: true, placeholder: "+15550102030", hint: "It must have messaged your WhatsApp number in the last 24 hours." },
  { name: "body", label: "Message", type: "textarea", required: true, defaultValue: "Please fill in this short form." },
  { name: "button_text", label: "Button", full: true, max: 30, defaultValue: "Open form" },
]

export function WhatsAppFlowsView() {
  const t = useT()
  const router = useRouter()
  const edit = (r: WhatsAppFlow) => router.push(`${EDITOR}?id=${r.id}`)
  const [testing, setTesting] = useState<WhatsAppFlow | null>(null)
  const answers = (r: WhatsAppFlow) => `/automations/whatsapp-flows/answers?id=${r.id}`
  const duplicate = useMutate((id: string) => whatsappFlowsApi.duplicate(id), { success: "Copied as a draft", invalidate: [["whatsapp-flows"]] })
  const test = useMutate((v: { id: string; body: { phone: string; body: string; button_text?: string | null } }) => whatsappFlowsApi.test(v.id, v.body), { success: "Test form sent" })
  const sync = useMutate(() => whatsappFlowsApi.sync(), { success: (r) => translate("Synced {count} flows from Meta", { count: r?.synced ?? 0 }), invalidate: [["whatsapp-flows"]] })
  const publish = useMutate((id: string) => whatsappFlowsApi.update(id, { status: "PUBLISHED" }), { success: "Flow published", invalidate: [["whatsapp-flows"]] })
  return (
    <>
      <PageHeader
        title="WhatsApp Flows"
        description="Native in-chat forms for sign-ups, bookings and surveys. Send them from chatbots, templates and campaigns."
        actions={
          <>
            <Button variant="outline" loading={sync.isPending} onClick={() => sync.mutate(undefined)}>
              <RefreshCw /> Sync from Meta
            </Button>
            <Link href={EDITOR} className={buttonClass("primary", "md")}>
              <Plus /> <T>New form</T>
            </Link>
          </>
        }
      >
        <AutomationsNav />
      </PageHeader>
      <CrudSection<WhatsAppFlow>
        queryKey={["whatsapp-flows"]}
        api={whatsappFlowsApi}
        entity="Flow"
        onRowClick={edit}
        rowActions={(r) => [
          { label: r.status === "DRAFT" ? "Edit" : "View", icon: r.status === "DRAFT" ? <Pencil /> : <Eye />, onSelect: () => edit(r) },
          { label: "Answers", icon: <ClipboardList />, onSelect: () => router.push(answers(r)) },
          { label: "Send a test", icon: <FlaskConical />, hidden: r.status !== "PUBLISHED", onSelect: () => setTesting(r) },
          { label: "Duplicate", icon: <Copy />, onSelect: () => duplicate.mutate(r.id) },

          {
            label: "Publish",
            icon: <Send />,
            hidden: r.status !== "DRAFT",
            onSelect: async () => {
              if (await confirm({ title: t("Publish {name}?", { name: r.name }), description: "Published flows can be sent to customers but can no longer be edited.", confirmLabel: "Publish" }))
                publish.mutate(r.id)
            },
          },
          {
            label: "Open preview",
            icon: <ExternalLink />,
            hidden: !r.preview_url,
            onSelect: () => (r.preview_url ? window.open(r.preview_url, "_blank", "noopener") : toast.error(t("No preview available"))),
          },
        ]}
        empty={{ title: "No forms yet", description: "Make a form here, or sync the ones you built in Meta." }}
        columns={[
          { key: "name", header: "Flow", cell: (r) => <span className="font-medium">{r.name}</span> },
          {
            key: "categories",
            header: "Categories",
            hideOnMobile: true,
            cell: (r) => (
              <span className="flex flex-wrap gap-1">
                {(r.categories ?? []).map((c) => (
                  <Badge key={c} tone="accent">
                    {t(humanize(c.toLowerCase()))}
                  </Badge>
                ))}
              </span>
            ),
          },
          { key: "status", header: "Status", cell: (r) => <StatusBadge status={r.status.toLowerCase()} /> },
          {
            key: "answers",
            header: "Answers",
            cell: (r) => (
              <Link href={answers(r)} onClick={(e) => e.stopPropagation()} className="font-medium tabular-nums text-primary hover:underline" aria-label={t("Answers to {name}", { name: r.name })}>
                {formatNumber(r.submissions_count ?? 0)}
              </Link>
            ),
          },
          { key: "created_at", header: "Created", hideOnMobile: true, cell: (r) => <span className="text-muted">{timeAgo(r.created_at)}</span> },
        ]}
      />
      <ResourceFormDialog
        open={!!testing}
        onClose={() => setTesting(null)}
        title={t("Send a test: {name}", { name: testing?.name ?? "" })}
        description="The answers are marked as a test and left out of the count."
        submitLabel="Send test"
        fields={TEST_FIELDS}
        onSubmit={(v) => test.mutateAsync({ id: testing!.id, body: { phone: String(v.phone), body: String(v.body), button_text: v.button_text ? String(v.button_text) : null } })}
      />

    </>
  )
}
