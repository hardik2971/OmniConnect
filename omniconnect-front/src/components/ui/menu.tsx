"use client"

import { useEffect, useRef, useState, type ReactNode } from "react"
import { AnimatePresence, motion } from "framer-motion"
import { cn } from "@/lib/utils"

export interface MenuItem {
  label: string
  icon?: ReactNode
  onSelect: () => void
  danger?: boolean
  disabled?: boolean
  hidden?: boolean
}

/** Lightweight anchored menu: click-outside + Escape close, arrow keys move focus. */
export function Menu({
  trigger,
  items,
  align = "end",
  className,
  children,
}: {
  trigger: (props: { onClick: () => void; "aria-expanded": boolean; "aria-haspopup": "menu" }) => ReactNode
  items?: MenuItem[]
  align?: "start" | "end"
  className?: string
  children?: ReactNode
}) {
  const [open, setOpen] = useState(false)
  const root = useRef<HTMLDivElement>(null)

  useEffect(() => {
    if (!open) return
    const onDown = (e: MouseEvent) => {
      if (!root.current?.contains(e.target as Node)) setOpen(false)
    }
    const onKey = (e: KeyboardEvent) => {
      if (e.key === "Escape") setOpen(false)
      if (e.key === "ArrowDown" || e.key === "ArrowUp") {
        const els = Array.from(root.current?.querySelectorAll<HTMLElement>("[role=menuitem]:not([disabled])") ?? [])
        const i = els.indexOf(document.activeElement as HTMLElement)
        const next = e.key === "ArrowDown" ? els[(i + 1) % els.length] : els[(i - 1 + els.length) % els.length]
        next?.focus()
        e.preventDefault()
      }
    }
    document.addEventListener("mousedown", onDown)
    document.addEventListener("keydown", onKey)
    return () => {
      document.removeEventListener("mousedown", onDown)
      document.removeEventListener("keydown", onKey)
    }
  }, [open])

  return (
    <div ref={root} className="relative inline-flex">
      {trigger({ onClick: () => setOpen((o) => !o), "aria-expanded": open, "aria-haspopup": "menu" })}
      <AnimatePresence>
        {open && (
          <motion.div
            role="menu"
            initial={{ opacity: 0, y: -6, scale: 0.97 }}
            animate={{ opacity: 1, y: 0, scale: 1 }}
            exit={{ opacity: 0, y: -4, scale: 0.98 }}
            transition={{ duration: 0.14 }}
            className={cn(
              "absolute top-full z-50 mt-1.5 min-w-[190px] origin-top rounded-xl border border-border bg-surface p-1 shadow-float",
              align === "end" ? "right-0" : "left-0",
              className,
            )}
            onClick={() => setOpen(false)}
          >
            {children}
            {items
              ?.filter((i) => !i.hidden)
              .map((item) => (
                <button
                  key={item.label}
                  role="menuitem"
                  disabled={item.disabled}
                  onClick={item.onSelect}
                  className={cn(
                    "flex w-full items-center gap-2.5 rounded-lg px-2.5 py-2 text-left text-sm transition-colors disabled:opacity-50 [&_svg]:size-4",
                    item.danger ? "text-danger hover:bg-danger-soft" : "text-fg hover:bg-surface-2",
                  )}
                >
                  {item.icon}
                  {item.label}
                </button>
              ))}
          </motion.div>
        )}
      </AnimatePresence>
    </div>
  )
}
