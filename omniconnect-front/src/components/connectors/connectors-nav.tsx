"use client"

import { SubNav } from "@/components/shared/sub-nav"

export function ConnectorsNav() {
  return (
    <SubNav
      className="mb-6"
      items={[
        { label: "API access", href: "/connectors/api" },
        { label: "API logs", href: "/connectors/api/logs" },
        { label: "Webhooks", href: "/connectors/webhooks" },
        { label: "Webhook logs", href: "/connectors/webhooks/logs" },
        { label: "API reference", href: "/connectors/reference" },
        { label: "Integrations", href: "/connectors/integrations" },
      ]}
    />
  )
}

/** Normalises option lists (`{ value, label }`, `{ key, label }` or plain strings) into select options. */
export function toOptions(raw?: ({ value?: string; key?: string; label?: string } | string)[]) {
  return (raw ?? []).flatMap((r) => {
    if (typeof r === "string") return [{ value: r, label: r }]
    const value = r.value ?? r.key
    return value ? [{ value, label: r.label ?? value }] : []
  })
}

export function StatusCode({ code }: { code?: number | null }) {
  if (!code) return <span className="font-mono text-xs text-muted">—</span>
  const tone = code < 300 ? "bg-success-soft text-success" : code < 500 ? "bg-warning-soft text-warning" : "bg-danger-soft text-danger"
  return <span className={`rounded-md px-1.5 py-0.5 font-mono text-xs font-medium ${tone}`}>{code}</span>
}
