"use client"

import { useT } from "@/lib/i18n"
import { cn, humanize } from "@/lib/utils"

export type Tone = "neutral" | "primary" | "accent" | "success" | "warning" | "danger" | "info"

const tones: Record<Tone, string> = {
  neutral: "bg-surface-2 text-muted",
  primary: "bg-primary-soft text-primary-strong",
  accent: "bg-accent-soft text-accent",
  success: "bg-success-soft text-success",
  warning: "bg-warning-soft text-warning",
  danger: "bg-danger-soft text-danger",
  info: "bg-info-soft text-info",
}

export function Badge({
  tone = "neutral",
  dot,
  className,
  children,
}: {
  tone?: Tone
  dot?: boolean
  className?: string
  children: React.ReactNode
}) {
  return (
    <span className={cn("inline-flex items-center gap-1.5 rounded-full px-2 py-0.5 text-xs font-medium whitespace-nowrap", tones[tone], className)}>
      {dot && <span className="size-1.5 rounded-full bg-current" />}
      {children}
    </span>
  )
}

const STATUS_TONES: Record<string, Tone> = {
  active: "success", approved: "success", completed: "success", delivered: "success", read: "info", paid: "success",
  connected: "success", published: "success", success: "success", solved: "neutral", answered: "success", captured: "success",
  sent: "primary", running: "primary", processing: "primary", open: "primary", live: "primary", fulfilled: "success",
  pending: "warning", scheduled: "accent", draft: "neutral", queued: "neutral", paused: "warning", created: "neutral", issued: "info",
  failed: "danger", rejected: "danger", error: "danger", cancelled: "danger", canceled: "danger", recovered: "success", "on-hold": "warning", expired: "danger", missed: "danger",
  blocked: "danger", disabled: "neutral", inactive: "neutral", refunded: "accent", deprecated: "neutral", unpaid: "warning",
}

export function StatusBadge({ status, className }: { status?: string | null; className?: string }) {
  const t = useT()
  const key = (status ?? "").toLowerCase()
  return (
    <Badge tone={STATUS_TONES[key] ?? "neutral"} dot className={className}>
      {t(humanize(status ?? "unknown"))}
    </Badge>
  )
}
