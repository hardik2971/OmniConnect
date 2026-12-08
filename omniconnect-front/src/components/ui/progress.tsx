"use client"

import { motion } from "framer-motion"
import { cn } from "@/lib/utils"

export function Progress({ value, className, tone = "primary" }: { value: number; className?: string; tone?: "primary" | "accent" | "danger" | "warning" }) {
  const pct = Math.max(0, Math.min(100, value))
  const color = { primary: "bg-primary", accent: "bg-accent", danger: "bg-danger", warning: "bg-warning" }[tone]
  return (
    <div className={cn("h-1.5 w-full overflow-hidden rounded-full bg-surface-2", className)} role="progressbar" aria-valuenow={pct} aria-valuemin={0} aria-valuemax={100}>
      <motion.div className={cn("h-full rounded-full", color)} initial={{ width: 0 }} animate={{ width: `${pct}%` }} transition={{ duration: 0.8, ease: [0.2, 0.7, 0.2, 1] }} />
    </div>
  )
}
