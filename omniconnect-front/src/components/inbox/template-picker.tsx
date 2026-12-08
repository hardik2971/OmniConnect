"use client"

import { useMemo, useState } from "react"
import { useQuery } from "@tanstack/react-query"
import { Search } from "lucide-react"
import { messageTemplatesApi } from "@/api/templates.api"
import { Dialog } from "@/components/ui/dialog"
import { Button } from "@/components/ui/button"
import { Field, Input } from "@/components/ui/input"
import { Badge } from "@/components/ui/badge"
import { SkeletonRows } from "@/components/ui/skeleton"
import { EmptyState, ErrorState } from "@/components/shared/states"
import { WhatsAppPreview, templateVariables } from "@/components/templates/whatsapp-preview"
import { cn } from "@/lib/utils"
import type { MessageTemplate } from "@/types/models"

/** Pick an approved template and fill its {{n}} variables. */
export function TemplatePicker({
  open,
  onClose,
  onSend,
  sending,
  submitLabel = "Send template",
}: {
  open: boolean
  onClose: () => void
  onSend: (t: MessageTemplate, variables: Record<string, string>) => void
  sending?: boolean
  submitLabel?: string
}) {
  const [search, setSearch] = useState("")
  const [picked, setPicked] = useState<MessageTemplate | null>(null)
  const [vars, setVars] = useState<Record<string, string>>({})
  const q = useQuery({
    queryKey: ["templates", "approved"],
    queryFn: () => messageTemplatesApi.list({ status: "APPROVED", per_page: 100 }),
    enabled: open,
  })
  const items = useMemo(
    () => (q.data?.items ?? []).filter((t) => t.name.toLowerCase().includes(search.toLowerCase())),
    [q.data, search],
  )
  const keys = picked ? templateVariables(picked.components) : []

  return (
    <Dialog
      open={open}
      onClose={onClose}
      size="xl"
      title="Send a template"
      description="Outside the 24-hour window, WhatsApp only allows approved templates."
      footer={
        <>
          <Button variant="ghost" onClick={onClose}>
            Cancel
          </Button>
          <Button disabled={!picked || keys.some((k) => !vars[k])} loading={sending} onClick={() => picked && onSend(picked, vars)}>
            {submitLabel}
          </Button>
        </>
      }
    >
      <div className="grid gap-5 md:grid-cols-[1fr_300px]">
        <div className="min-w-0 space-y-3">
          <Input icon={<Search />} placeholder="Search approved templates" value={search} onChange={(e) => setSearch(e.target.value)} />
          <div className="scrollbar-thin max-h-[320px] space-y-1 overflow-y-auto">
            {q.isLoading ? (
              <SkeletonRows rows={4} />
            ) : q.error ? (
              <ErrorState error={q.error} onRetry={() => q.refetch()} />
            ) : items.length === 0 ? (
              <EmptyState compact title="No approved templates" description="Create one in Campaigns, then wait for Meta's approval." />
            ) : (
              items.map((t) => (
                <button
                  key={t.id}
                  onClick={() => {
                    setPicked(t)
                    setVars({})
                  }}
                  className={cn(
                    "flex w-full items-center justify-between gap-3 rounded-lg border px-3 py-2 text-left transition-colors",
                    picked?.id === t.id ? "border-primary bg-primary-soft/50" : "border-transparent hover:bg-surface-2",
                  )}
                >
                  <span className="min-w-0">
                    <span className="block truncate text-sm font-medium">{t.name}</span>
                    <span className="text-xs text-muted">{t.language}</span>
                  </span>
                  <Badge tone="accent">{t.category.toLowerCase()}</Badge>
                </button>
              ))
            )}
          </div>
          {keys.length > 0 && (
            <div className="grid gap-3 border-t border-border pt-3 sm:grid-cols-2">
              {keys.map((k) => (
                <Field key={k} label={`Variable {{${k}}}`}>
                  <Input value={vars[k] ?? ""} onChange={(e) => setVars({ ...vars, [k]: e.target.value })} />
                </Field>
              ))}
            </div>
          )}
        </div>
        <WhatsAppPreview components={picked?.components ?? []} variables={vars} empty="Pick a template to preview it." />
      </div>
    </Dialog>
  )
}
