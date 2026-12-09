"use client"

import { useState } from "react"
import { Braces, ExternalLink, RefreshCw, Send } from "lucide-react"
import { toast } from "sonner"
import { whatsappFlowsApi } from "@/api/automations.api"
import { Button } from "@/components/ui/button"
import { Dialog } from "@/components/ui/dialog"
import { Textarea } from "@/components/ui/input"
import { Badge, StatusBadge } from "@/components/ui/badge"
import { CrudSection } from "@/components/shared/crud-page"
import { PageHeader } from "@/components/shared/page-header"
import { confirm } from "@/components/shared/confirm"
import { AutomationsNav } from "@/components/automations/automations-nav"
import { useMutate } from "@/hooks/use-mutate"
import { humanize, timeAgo } from "@/lib/utils"
import type { WhatsAppFlow } from "@/types/models"

const CATEGORIES = ["SIGN_UP", "SIGN_IN", "APPOINTMENT_BOOKING", "LEAD_GENERATION", "CONTACT_US", "CUSTOMER_SUPPORT", "SURVEY", "OTHER"].map((c) => ({
  value: c,
  label: humanize(c.toLowerCase()),
}))

function JsonEditor({ flow, onClose }: { flow: WhatsAppFlow | null; onClose: () => void }) {
  const [text, setText] = useState(() => (flow?.json ? JSON.stringify(flow.json, null, 2) : '{\n  "version": "6.0",\n  "screens": []\n}'))
  const [error, setError] = useState("")
  const save = useMutate((json: unknown) => whatsappFlowsApi.update(flow!.id, { json }), { success: "Flow JSON saved", invalidate: [["whatsapp-flows"]], onSuccess: onClose })
  return (
    <Dialog
      open={!!flow}
      onClose={onClose}
      size="lg"
      title={`Flow JSON: ${flow?.name ?? ""}`}
      description="Screens, components and routing, in Meta's Flow JSON format."
      footer={
        <>
          <Button variant="ghost" onClick={onClose}>
            Cancel
          </Button>
          <Button
            loading={save.isPending}
            disabled={!!flow && flow.status !== "DRAFT"}
            onClick={() => {
              try {
                const parsed = JSON.parse(text)
                setError("")
                save.mutate(parsed)
              } catch (e) {
                setError((e as Error).message)
              }
            }}
          >
            Save JSON
          </Button>
        </>
      }
    >
      {flow && flow.status !== "DRAFT" && (
        <p className="mb-3 rounded-lg bg-warning-soft p-3 text-sm text-warning">
          {flow.status === "DEPRECATED" ? "Deprecated flows are read-only." : "Published flows can't be edited. Clone it in Meta to make changes."}
        </p>
      )}
      <Textarea value={text} onChange={(e) => setText(e.target.value)} className="min-h-[360px] font-mono text-xs" spellCheck={false} />
      {error && <p className="mt-2 text-xs text-danger">Invalid JSON: {error}</p>}
    </Dialog>
  )
}

export function WhatsAppFlowsView() {
  const [editing, setEditing] = useState<WhatsAppFlow | null>(null)
  const sync = useMutate(() => whatsappFlowsApi.sync(), { success: (r) => `Synced ${r?.synced ?? 0} flows from Meta`, invalidate: [["whatsapp-flows"]] })
  const publish = useMutate((id: string) => whatsappFlowsApi.update(id, { status: "PUBLISHED" }), { success: "Flow published", invalidate: [["whatsapp-flows"]] })
  return (
    <>
      <PageHeader
        title="WhatsApp Flows"
        description="Native in-chat forms for sign-ups, bookings and surveys. Send them from chatbots, templates and campaigns."
        actions={
          <Button variant="outline" loading={sync.isPending} onClick={() => sync.mutate(undefined)}>
            <RefreshCw /> Sync from Meta
          </Button>
        }
      >
        <AutomationsNav />
      </PageHeader>
      <CrudSection<WhatsAppFlow>
        queryKey={["whatsapp-flows"]}
        api={whatsappFlowsApi}
        entity="Flow"
        createLabel="New flow"
        fields={[
          { name: "name", label: "Name", required: true, placeholder: "Book a table" },
          { name: "categories", label: "Categories", type: "multiselect", options: CATEGORIES, required: true },
        ]}
        onRowClick={setEditing}
        rowActions={(r) => [
          { label: "Edit JSON", icon: <Braces />, onSelect: () => setEditing(r) },
          {
            label: "Publish",
            icon: <Send />,
            hidden: r.status !== "DRAFT",
            onSelect: async () => {
              if (await confirm({ title: `Publish ${r.name}?`, description: "Published flows can be sent to customers but can no longer be edited.", confirmLabel: "Publish" }))
                publish.mutate(r.id)
            },
          },
          {
            label: "Open preview",
            icon: <ExternalLink />,
            hidden: !r.preview_url,
            onSelect: () => (r.preview_url ? window.open(r.preview_url, "_blank", "noopener") : toast.error("No preview available")),
          },
        ]}
        empty={{ title: "No flows yet", description: "Create a flow here or sync the ones you built in Meta's Flow Builder." }}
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
                    {humanize(c.toLowerCase())}
                  </Badge>
                ))}
              </span>
            ),
          },
          { key: "status", header: "Status", cell: (r) => <StatusBadge status={r.status} /> },
          { key: "created_at", header: "Created", hideOnMobile: true, cell: (r) => <span className="text-muted">{timeAgo(r.created_at)}</span> },
        ]}
      />
      {editing && <JsonEditor key={editing.id} flow={editing} onClose={() => setEditing(null)} />}
    </>
  )
}
