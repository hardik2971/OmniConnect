"use client"

import { useId } from "react"
import { motion } from "framer-motion"
import Link from "next/link"
import { useTn } from "@/lib/i18n"
import { cn } from "@/lib/utils"

export interface TabItem<T extends string = string> {
  value: T
  label: React.ReactNode
  count?: number
  href?: string
}

/** Segmented tabs with an animated pill. Pass `href` on items for route tabs. */
export function Tabs<T extends string>({
  items,
  value,
  onChange,
  className,
  size = "md",
}: {
  items: TabItem<T>[]
  value: T
  onChange?: (v: T) => void
  className?: string
  size?: "sm" | "md"
}) {
  const id = useId()
  const tn = useTn()
  return (
    <div role="tablist" className={cn("scrollbar-thin inline-flex max-w-full items-center gap-1 overflow-x-auto rounded-xl bg-surface-2 p-1", className)}>
      {items.map((item) => {
        const active = item.value === value
        const inner = (
          <>
            {active && (
              <motion.span
                layoutId={`tab-${id}`}
                className="absolute inset-0 rounded-lg bg-surface shadow-soft"
                transition={{ type: "spring", stiffness: 500, damping: 38 }}
              />
            )}
            <span className="relative flex items-center gap-1.5">
              {tn(item.label)}
              {item.count !== undefined && (
                <span className={cn("rounded-full px-1.5 text-[11px] tabular-nums", active ? "bg-primary-soft text-primary-strong" : "bg-border/60 text-muted")}>
                  {item.count}
                </span>
              )}
            </span>
          </>
        )
        const cls = cn(
          "relative shrink-0 rounded-lg font-medium transition-colors",
          size === "sm" ? "px-2.5 py-1 text-[13px] pointer-coarse:py-2.5" : "px-3.5 py-1.5 text-sm pointer-coarse:py-2.5",
          active ? "text-fg" : "text-muted hover:text-fg",
        )
        return item.href ? (
          <Link key={item.value} href={item.href} role="tab" aria-selected={active} className={cls}>
            {inner}
          </Link>
        ) : (
          <button key={item.value} role="tab" aria-selected={active} className={cls} onClick={() => onChange?.(item.value)}>
            {inner}
          </button>
        )
      })}
    </div>
  )
}
