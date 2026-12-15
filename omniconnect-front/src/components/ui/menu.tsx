"use client"

import { useEffect, useRef, useState, type CSSProperties, type MouseEvent as ReactMouseEvent, type ReactNode } from "react"
import { createPortal } from "react-dom"
import { AnimatePresence, motion } from "framer-motion"
import { useT } from "@/lib/i18n"
import { cn } from "@/lib/utils"

export interface MenuItem {
  label: string
  icon?: ReactNode
  onSelect: () => void
  danger?: boolean
  disabled?: boolean
  hidden?: boolean
}

/** Viewport position for a portalled panel: under the trigger, or above it when there is no room below. */
function anchoredStyle(el: HTMLElement, align: "start" | "end"): CSSProperties {
  const r = el.getBoundingClientRect()
  const below = window.innerHeight - r.bottom
  const style: CSSProperties = { position: "fixed" }
  if (below < 260 && r.top > below) style.bottom = window.innerHeight - r.top + 6
  else style.top = r.bottom + 6
  if (align === "end") style.right = Math.max(8, window.innerWidth - r.right)
  else style.left = Math.max(8, r.left)
  return style
}

/**
 * Lightweight anchored menu: click-outside + Escape close, arrow keys move focus.
 * `portal` renders the panel on document.body so it is never clipped by a scrolling table or card.
 */
export function Menu({
  trigger,
  items,
  align = "end",
  className,
  children,
  portal = false,
}: {
  trigger: (props: { onClick: (e?: ReactMouseEvent<HTMLElement>) => void; "aria-expanded": boolean; "aria-haspopup": "menu" }) => ReactNode
  items?: MenuItem[]
  align?: "start" | "end"
  className?: string
  children?: ReactNode
  portal?: boolean
}) {
  const t = useT()
  const [open, setOpen] = useState(false)
  const [pos, setPos] = useState<CSSProperties | null>(null)
  const root = useRef<HTMLDivElement>(null)
  const panel = useRef<HTMLDivElement>(null)

  useEffect(() => {
    if (!open) return
    const onDown = (e: MouseEvent) => {
      const target = e.target as Node
      if (!root.current?.contains(target) && !panel.current?.contains(target)) setOpen(false)
    }
    const onKey = (e: KeyboardEvent) => {
      if (e.key === "Escape") setOpen(false)
      if (e.key === "ArrowDown" || e.key === "ArrowUp") {
        const els = Array.from(panel.current?.querySelectorAll<HTMLElement>("[role=menuitem]:not([disabled])") ?? [])
        const i = els.indexOf(document.activeElement as HTMLElement)
        const next = e.key === "ArrowDown" ? els[(i + 1) % els.length] : els[(i - 1 + els.length) % els.length]
        next?.focus()
        e.preventDefault()
      }
    }
    // A portalled panel is positioned once; close it rather than let it drift when the page moves.
    const onMove = (e: Event) => {
      if (portal && !panel.current?.contains(e.target as Node)) setOpen(false)
    }
    document.addEventListener("mousedown", onDown)
    document.addEventListener("keydown", onKey)
    window.addEventListener("scroll", onMove, true)
    window.addEventListener("resize", onMove)
    return () => {
      document.removeEventListener("mousedown", onDown)
      document.removeEventListener("keydown", onKey)
      window.removeEventListener("scroll", onMove, true)
      window.removeEventListener("resize", onMove)
    }
  }, [open, portal])

  // Positions from the clicked trigger (not a ref) so nothing reads refs during render.
  const toggle = (e?: ReactMouseEvent<HTMLElement>) => {
    if (!open && portal && e?.currentTarget) setPos(anchoredStyle(e.currentTarget, align))
    setOpen((o) => !o)
  }

  const content = (
    <AnimatePresence>
      {open && (
        <motion.div
          ref={panel}
          role="menu"
          initial={{ opacity: 0, y: -6, scale: 0.97 }}
          animate={{ opacity: 1, y: 0, scale: 1 }}
          exit={{ opacity: 0, y: -4, scale: 0.98 }}
          transition={{ duration: 0.14 }}
          style={portal ? (pos ?? undefined) : undefined}
          className={cn(
            "z-50 min-w-[190px] origin-top rounded-xl border border-border bg-surface p-1 shadow-float",
            !portal && "absolute top-full mt-1.5",
            !portal && (align === "end" ? "right-0" : "left-0"),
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
                {t(item.label)}
              </button>
            ))}
        </motion.div>
      )}
    </AnimatePresence>
  )

  return (
    <div ref={root} className="relative inline-flex">
      {trigger({ onClick: toggle, "aria-expanded": open, "aria-haspopup": "menu" })}
      {portal && typeof document !== "undefined" ? createPortal(content, document.body) : content}
    </div>
  )
}
