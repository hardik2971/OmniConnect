"use client"

import { useMemo, useState } from "react"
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
import type { AutomationTemplateRow, TemplateStatusRow } from "@/api/commerce.api"
import { useMutate } from "@/hooks/use-mutate"
import { humanize } from "@/lib/utils"
import { useT } from "@/lib/i18n"

/** Lists the WhatsApp templates a commerce feature needs and lets the user create the missing ones in one click. */
export function TemplatesProvisionCard({
  title = "Message templates",
  description,
  queryKey,
  load,
  provision,
  readOnly,
}: {
  title?: string
  description?: string
  queryKey: readonly unknown[]
  load: () => Promise<TemplateStatusRow[]>
  provision: () => Promise<unknown>
  /** Shows the list without the create button (the member may not create them). */
  readOnly?: boolean
}) {
  const tr = useT()
  const q = useQuery({ queryKey, queryFn: load })
  const m = useMutate(() => provision(), { success: "Templates submitted to WhatsApp for approval", invalidate: [queryKey] })
  const rows = Array.isArray(q.data) ? q.data : []
  const missing = rows.some((r) => r.status === "missing" || r.status === "rejected")
  return (
    <Card>
      <CardHeader
        title={title}
        description={description ?? "These templates are sent automatically. Create any that are missing and Meta reviews them, usually within minutes."}
        action={
          readOnly ? undefined : (
            <Button size="sm" variant={missing ? "primary" : "outline"} disabled={!missing} loading={m.isPending} onClick={() => m.mutate()}>
              <Sparkles /> Create missing templates
            </Button>
          )
        }
      />
      <CardBody>
        {q.isLoading ? (
          <SkeletonRows rows={3} />
        ) : q.error ? (
          <ErrorState error={q.error} onRetry={() => q.refetch()} />
        ) : rows.length === 0 ? (
          <EmptyState compact icon={<FileCheck2 />} title="No templates needed" description="This feature sends no automatic templates." />
        ) : (
          <ul className="divide-y divide-border">
            {rows.map((t) => (
              <li key={t.key} className="flex items-center justify-between gap-3 py-2.5">
                <div className="min-w-0">
                  <p className="truncate text-sm font-medium">{tr(t.label ?? humanize(t.key))}</p>
                  <p className="truncate font-mono text-xs text-muted">{t.name}</p>
                </div>
                <StatusBadge status={t.status} />
              </li>
            ))}
          </ul>
        )}
      </CardBody>
    </Card>
  )
}

export interface AutomationEvent {
  key: string
  label: string
  /** When it is sent, e.g. "When you set an order to Processing". */
  hint: string
  /** Settings key that turns the event on/off. */
  settingKey: string
  /** Variables a custom template can use. */
  vars: string[]
}

const VAR_LABELS: Record<string, string> = {
  customer_name: "Customer name",
  order_number: "Order number",
  order_total: "Order total",
  currency: "Currency",
  payment_url: "Payment link",
  order_status_url: "Order status page",
  tracking_number: "Tracking number",
  tracking_url: "Tracking link",
  recovery_url: "Cart recovery link",
}

/** `{{1}}`, `{{name}}` … in a template's BODY, in order of first use. */
function bodyTokens(components: unknown): string[] {
  const list = Array.isArray(components) ? (components as { type?: string; text?: string }[]) : []
  const body = list.find((c) => String(c.type).toUpperCase() === "BODY")
  const out: string[] = []
  for (const m of (body?.text ?? "").matchAll(/\{\{([^}]+)\}\}/g)) {
    const t = m[1].trim()
    if (t && !out.includes(t)) out.push(t)
  }
  return out
}

function VariableMapping({
  templateId,
  vars,
  mapping,
  onChange,
}: {
  templateId: string
  vars: string[]
  mapping: Record<string, string>
  onChange: (m: Record<string, string>) => void
}) {
  const tr = useT()
  const q = useQuery({ queryKey: ["message-templates", templateId], queryFn: () => messageTemplatesApi.get(templateId) })
  const tokens = bodyTokens(q.data?.components)
  if (q.isLoading) return <SkeletonRows rows={1} />
  if (q.error) return <ErrorState error={q.error} onRetry={() => q.refetch()} />
  if (tokens.length === 0) return <p className="text-xs text-muted">{tr("This template has no variables.")}</p>
  return (
    <div className="grid grid-cols-1 gap-2 sm:grid-cols-2">
      {tokens.map((t) => (
        <label key={t} className="flex items-center gap-2 text-xs">
          <span className="w-16 shrink-0 font-mono text-muted">{`{{${t}}}`}</span>
          <Select aria-label={tr("Value for {token}", { token: `{{${t}}}` })} value={mapping[t] ?? ""} onChange={(e) => onChange({ ...mapping, [t]: e.target.value })} className="h-8 text-[13px]">
            <option value="">Leave blank</option>
            {vars.map((v) => (
              <option key={v} value={v}>
                {VAR_LABELS[v] ?? humanize(v)}
              </option>
            ))}
          </Select>
        </label>
      ))}
    </div>
  )
}

/**
 * Each automatic message: an on/off switch (saved right away to the feature's settings) and the
 * template it sends — the built-in one, or a custom template with its variables mapped.
 */
export function AutomationTemplatesCard({
  title = "Automatic messages",
  description = "Turn each message on or off and choose the template it sends.",
  events,
  settings,
  templates,
  locked,
}: {
  title?: string
  description?: string
  events: AutomationEvent[]
  settings: { queryKey: readonly unknown[]; load: () => Promise<object>; save: (patch: Record<string, boolean>) => Promise<unknown> }
  templates: { queryKey: readonly unknown[]; load: () => Promise<AutomationTemplateRow[]>; save: (rows: AutomationTemplateRow[]) => Promise<unknown> }
  /** Rendered above the list, and disables editing, when the feature is unavailable (e.g. add-on inactive). */
  locked?: React.ReactNode
}) {
  const tr = useT()
  const s = useQuery({ queryKey: settings.queryKey, queryFn: settings.load })
  const t = useQuery({ queryKey: templates.queryKey, queryFn: templates.load })
  const names = useQuery({ queryKey: ["message-templates", "names"], queryFn: messageTemplatesApi.names })
  const [draft, setDraft] = useState<Record<string, AutomationTemplateRow> | null>(null)

  const saved = useMemo(() => {
    const out: Record<string, AutomationTemplateRow> = {}
    const rows = Array.isArray(t.data) ? t.data : []
    for (const e of events) {
      const r = rows.find((x) => x.event_key === e.key)
      const custom = r?.mode === "custom" && !!r.template_name
      const map = r?.variable_mapping
      out[e.key] = {
        event_key: e.key,
        mode: custom ? "custom" : "default",
        template_name: custom ? (r?.template_name ?? null) : null,
        variable_mapping: custom && map && typeof map === "object" && !Array.isArray(map) ? { ...map } : {},
      }
    }
    return out
  }, [t.data, events])
  const value = draft ?? saved
  const toggles = (s.data ?? {}) as Record<string, unknown>

  const toggle = useMutate((patch: Record<string, boolean>) => settings.save(patch), { success: "Saved", invalidate: [settings.queryKey] })
  const save = useMutate((rows: AutomationTemplateRow[]) => templates.save(rows), {
    success: "Automatic messages saved",
    invalidate: [templates.queryKey],
    onSuccess: () => setDraft(null),
  })
  const update = (k: string, patch: Partial<AutomationTemplateRow>) => setDraft({ ...value, [k]: { ...value[k], ...patch } })
  const templateOptions = Array.isArray(names.data) ? names.data : []

  return (
    <Card>
      <CardHeader
        title={title}
        description={description}
        action={
          locked ? undefined : (
            <Button
              size="sm"
              disabled={!draft}
              loading={save.isPending}
              onClick={() =>
                save.mutate(
                  Object.values(value).map((r) => {
                    const custom = r.mode === "custom" && !!r.template_name
                    return { event_key: r.event_key, mode: custom ? "custom" : "default", template_name: custom ? r.template_name : null, variable_mapping: custom ? r.variable_mapping : {} }
                  }),
                )
              }
            >
              <Save /> Save templates
            </Button>
          )
        }
      />
      <CardBody>
        {locked}
        {s.isLoading || t.isLoading ? (
          <SkeletonRows rows={4} />
        ) : s.error || t.error ? (
          <ErrorState error={s.error ?? t.error} onRetry={() => (s.error ? s.refetch() : t.refetch())} />
        ) : (
          <ul className="divide-y divide-border">
            {events.map((e) => {
              const row = value[e.key]
              const chosen = templateOptions.find((o) => o.name === row.template_name)
              return (
                <li key={e.key} className="space-y-2 py-3">
                  <div className="flex flex-col gap-2 sm:flex-row sm:items-center">
                    <div className="flex flex-1 items-center gap-3">
                      <Switch
                        label={tr("Send {message}", { message: tr(e.label) })}
                        checked={Boolean(toggles[e.settingKey])}
                        disabled={!!locked || toggle.isPending}
                        onCheckedChange={(on) => toggle.mutate({ [e.settingKey]: on })}
                      />
                      <div className="min-w-0">
                        <p className="text-sm font-medium">{tr(e.label)}</p>
                        <p className="text-xs text-muted">{tr(e.hint)}</p>
                      </div>
                    </div>
                    <Select
                      aria-label={tr("Template for {message}", { message: tr(e.label) })}
                      value={row.mode === "custom" && row.template_name ? row.template_name : ""}
                      disabled={!!locked}
                      onChange={(ev) =>
                        update(
                          e.key,
                          ev.target.value
                            ? { mode: "custom", template_name: ev.target.value, variable_mapping: {} }
                            : { mode: "default", template_name: null, variable_mapping: {} },
                        )
                      }
                      className="h-9 sm:w-64"
                    >
                      <option value="">Built-in template</option>
                      {row.mode === "custom" && row.template_name && !chosen && <option value={row.template_name}>{row.template_name}</option>}
                      {templateOptions.map((o) => (
                        <option key={o.id} value={o.name}>
                          {o.name} ({o.language})
                        </option>
                      ))}
                    </Select>
                  </div>
                  {row.mode === "custom" && chosen && !locked && (
                    <div className="rounded-lg bg-surface-2/60 p-3 sm:ml-14">
                      <VariableMapping templateId={chosen.id} vars={e.vars} mapping={row.variable_mapping} onChange={(m) => update(e.key, { variable_mapping: m })} />
                    </div>
                  )}
                </li>
              )
            })}
          </ul>
        )}
      </CardBody>
    </Card>
  )
}
