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
        { label: "Integrations", href: "/connectors/integrations" },
      ]}
    />
  )
}

/** Endpoints return either plain keys or `{ key, label }` objects; normalise to options. */
export function toOptions(raw?: ({ key: string; label?: string; description?: string } | string)[]) {
  return (raw ?? []).map((r) => (typeof r === "string" ? { value: r, label: r } : { value: r.key, label: r.label ?? r.key }))
}

export function StatusCode({ code }: { code?: number | null }) {
  if (!code) return <span className="font-mono text-xs text-muted">—</span>
  const tone = code < 300 ? "bg-success-soft text-success" : code < 500 ? "bg-warning-soft text-warning" : "bg-danger-soft text-danger"
  return <span className={`rounded-md px-1.5 py-0.5 font-mono text-xs font-medium ${tone}`}>{code}</span>
}
