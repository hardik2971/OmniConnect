"use client"

import { motion } from "framer-motion"
import { TrendingDown, TrendingUp } from "lucide-react"
import { AnimatedCounter } from "@/components/shared/animated-counter"
import { Skeleton } from "@/components/ui/skeleton"
import { useT } from "@/lib/i18n"
import { cn, formatNumber } from "@/lib/utils"

export function StatCard({
  label,
  value,
  icon,
  delta,
  hint,
  format = formatNumber,
  loading,
  tone = "primary",
  className,
}: {
  label: string
  value: number | null | undefined
  icon?: React.ReactNode
  delta?: number | null
  hint?: string
  format?: (n: number) => string
  loading?: boolean
  tone?: "primary" | "accent" | "info" | "warning" | "danger"
  className?: string
}) {
  const t = useT()
  const toneCls = {
    primary: "bg-primary-soft text-primary-strong",
    accent: "bg-accent-soft text-accent",
    info: "bg-info-soft text-info",
    warning: "bg-warning-soft text-warning",
    danger: "bg-danger-soft text-danger",
  }[tone]
  const up = (delta ?? 0) >= 0
  return (
    <motion.div
      whileHover={{ y: -2 }}
      transition={{ type: "spring", stiffness: 400, damping: 28 }}
      className={cn("group relative overflow-hidden rounded-[var(--radius-lg)] border border-border bg-surface p-4 shadow-soft hover:shadow-lift", className)}
    >
      <div className="flex items-start justify-between gap-3">
        <p className="text-[13px] font-medium text-muted">{t(label)}</p>
        {icon && <span className={cn("flex size-8 items-center justify-center rounded-lg [&_svg]:size-4", toneCls)}>{icon}</span>}
      </div>
      <div className="mt-2 font-display text-[22px] font-semibold sm:text-[28px] leading-none tracking-tight tabular-nums text-fg">
        {loading ? <Skeleton className="h-7 w-24" /> : <AnimatedCounter value={Number(value ?? 0)} format={format} />}
      </div>
      <div className="mt-2 flex min-h-5 items-center gap-2 text-xs">
        {delta !== undefined && delta !== null && !loading && (
          <span className={cn("inline-flex items-center gap-0.5 font-medium", up ? "text-success" : "text-danger")}>
            {up ? <TrendingUp className="size-3.5" /> : <TrendingDown className="size-3.5" />}
            {Math.abs(delta).toFixed(1)}%
          </span>
        )}
        {hint && <span className="text-muted">{t(hint)}</span>}
      </div>
    </motion.div>
  )
}

/** Percentage change helper for KPI deltas. */
export function pctChange(current?: number, previous?: number): number | null {
  if (current === undefined || previous === undefined) return null
  if (!previous) return current ? 100 : 0
  return ((current - previous) / previous) * 100
}
