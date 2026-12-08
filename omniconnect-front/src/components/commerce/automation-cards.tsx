"use client"

import { useState } from "react"
import { useQuery } from "@tanstack/react-query"
import { FileCheck2, Save, Sparkles } from "lucide-react"
import { StatusBadge } from "@/components/ui/badge"
import { Button } from "@/components/ui/button"
import { Card, CardBody, CardHeader } from "@/components/ui/card"
import { Select } from "@/components/ui/input"
import { Switch } from "@/components/ui/switch"
import { SkeletonRows } from "@/components/ui/skeleton"
import { EmptyState, ErrorState } from "@/components/shared/states"
import { messageTemplatesApi } from "@/api/templates.api"
import { useMutate } from "@/hooks/use-mutate"
import { humanize } from "@/lib/utils"

/** Lists the WhatsApp templates a commerce feature needs and lets the user create them in one click. */
export function TemplatesProvisionCard({
  title = "Message templates",
  description,
  queryKey,
  load,
  provision,
}: {
  title?: string
  description?: string
  queryKey: readonly unknown[]
  load: () => Promise<{ key: string; name: string; status?: string; provisioned?: boolean }[]>
  provision: () => Promise<unknown>
}) {
  const q = useQuery({ queryKey, queryFn: load })
  const m = useMutate(() => provision(), { success: "Templates submitted to WhatsApp for approval", invalidate: [queryKey] })
  const rows = q.data ?? []
  const missing = rows.some((r) => !r.status && !r.provisioned)
  return (
    <Card>
      <CardHeader
        title={title}
        description={description ?? "These templates are sent automatically. Create any that are missing and Meta reviews them, usually within minutes."}
        action={
          <Button size="sm" variant={missing || rows.length === 0 ? "primary" : "outline"} loading={m.isPending} onClick={() => m.mutate()}>
            <Sparkles /> Create missing templates
          </Button>
        }
      />
      <CardBody>
        {q.isLoading ? (
          <SkeletonRows rows={3} />
        ) : q.error ? (
          <ErrorState error={q.error} onRetry={() => q.refetch()} />
        ) : rows.length === 0 ? (
          <EmptyState compact icon={<FileCheck2 />} title="No templates created yet" description="Create the templates to start sending automatic updates." />
        ) : (
          <ul className="divide-y divide-border">
            {rows.map((t) => (
              <li key={t.key} className="flex items-center justify-between gap-3 py-2.5">
                <div className="min-w-0">
                  <p className="truncate text-sm font-medium">{humanize(t.key)}</p>
                  <p className="truncate font-mono text-xs text-muted">{t.name}</p>
                </div>
                <StatusBadge status={t.status ?? (t.provisioned ? "pending" : "missing")} />
              </li>
            ))}
          </ul>
        )}
      </CardBody>
    </Card>
  )
}

type Mapping = Record<string, { enabled?: boolean; template?: string | null } | string | boolean | null>

function normalise(raw: Record<string, unknown> | undefined, events: string[]) {
  const out: Record<string, { enabled: boolean; template: string }> = {}
  const keys = new Set([...events, ...Object.keys(raw ?? {})])
  for (const k of keys) {
    const v = (raw as Mapping | undefined)?.[k]
    if (v && typeof v === "object") out[k] = { enabled: v.enabled ?? true, template: v.template ?? "" }
    else if (typeof v === "string") out[k] = { enabled: true, template: v }
    else out[k] = { enabled: Boolean(v), template: "" }
  }
  return out
}

/** Map each commerce event to the template it sends, with a per-event on/off switch. */
export function AutomationTemplatesCard({
  title = "Automatic messages",
  description = "Choose which message goes out at each step of an order.",
  queryKey,
  load,
  save,
  events,
}: {
  title?: string
  description?: string
  queryKey: readonly unknown[]
  load: () => Promise<Record<string, unknown>>
  save: (body: Record<string, unknown>) => Promise<unknown>
  events: string[]
}) {
  const q = useQuery({ queryKey, queryFn: load })
  const names = useQuery({ queryKey: ["message-templates", "names"], queryFn: messageTemplatesApi.names })
  const [draft, setDraft] = useState<Record<string, { enabled: boolean; template: string }> | null>(null)
  const value = draft ?? normalise(q.data, events)
  const m = useMutate((body: Record<string, unknown>) => save(body), {
    success: "Automatic messages saved",
    invalidate: [queryKey],
    onSuccess: () => setDraft(null),
  })
  const update = (k: string, patch: Partial<{ enabled: boolean; template: string }>) => setDraft({ ...value, [k]: { ...value[k], ...patch } })

  return (
    <Card>
      <CardHeader
        title={title}
        description={description}
        action={
          <Button size="sm" disabled={!draft} loading={m.isPending} onClick={() => m.mutate(value)}>
            <Save /> Save
          </Button>
        }
      />
      <CardBody>
        {q.isLoading ? (
          <SkeletonRows rows={4} />
        ) : q.error ? (
          <ErrorState error={q.error} onRetry={() => q.refetch()} />
        ) : (
          <ul className="divide-y divide-border">
            {Object.entries(value).map(([k, v]) => (
              <li key={k} className="flex flex-col gap-2 py-3 sm:flex-row sm:items-center">
                <div className="flex flex-1 items-center gap-3">
                  <Switch label={`Send ${humanize(k)}`} checked={v.enabled} onCheckedChange={(enabled) => update(k, { enabled })} />
                  <span className="text-sm font-medium">{humanize(k)}</span>
                </div>
                <Select
                  aria-label={`Template for ${humanize(k)}`}
                  value={v.template}
                  disabled={!v.enabled}
                  onChange={(e) => update(k, { template: e.target.value })}
                  className="h-9 sm:w-64"
                >
                  <option value="">Default template</option>
                  {(names.data ?? []).map((t) => (
                    <option key={t.id} value={t.name}>
                      {t.name} ({t.language})
                    </option>
                  ))}
                </Select>
              </li>
            ))}
          </ul>
        )}
      </CardBody>
    </Card>
  )
}
