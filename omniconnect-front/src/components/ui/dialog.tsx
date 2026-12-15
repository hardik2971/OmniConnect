"use client"

import { useEffect, useRef, useSyncExternalStore, type ReactNode } from "react"
import { createPortal } from "react-dom"
import { AnimatePresence, motion } from "framer-motion"
import { X } from "lucide-react"
import { useT, useTn } from "@/lib/i18n"
import { cn } from "@/lib/utils"

const subscribe = () => () => {}
export function useMounted() {
  return useSyncExternalStore(subscribe, () => true, () => false)
}

function useOverlayBehaviour(open: boolean, onClose: () => void, panel: React.RefObject<HTMLDivElement | null>) {
  // Callers pass inline onClose arrows: keep the latest in a ref so the effect (focus capture,
  // autofocus, restore) runs once per open, not on every parent render (which stole keystrokes).
  const onCloseRef = useRef(onClose)
  useEffect(() => {
    onCloseRef.current = onClose
  }, [onClose])
  useEffect(() => {
    if (!open) return
    const prevFocus = document.activeElement as HTMLElement | null
    const onKey = (e: KeyboardEvent) => {
      if (e.key === "Escape") {
        e.stopPropagation()
        onCloseRef.current()
      }
      if (e.key === "Tab" && panel.current) {
        const items = panel.current.querySelectorAll<HTMLElement>(
          'a[href],button:not([disabled]),textarea,input:not([disabled]),select,[tabindex]:not([tabindex="-1"])',
        )
        if (!items.length) return
        const first = items[0]
        const last = items[items.length - 1]
        if (e.shiftKey && document.activeElement === first) {
          e.preventDefault()
          last.focus()
        } else if (!e.shiftKey && document.activeElement === last) {
          e.preventDefault()
          first.focus()
        }
      }
    }
    document.addEventListener("keydown", onKey)
    const overflow = document.body.style.overflow
    document.body.style.overflow = "hidden"
    const t = setTimeout(() => {
      const target = panel.current?.querySelector<HTMLElement>("[data-autofocus],input,textarea,select") ?? panel.current
      target?.focus()
    }, 30)
    return () => {
      clearTimeout(t)
      document.removeEventListener("keydown", onKey)
      document.body.style.overflow = overflow
      prevFocus?.focus?.()
    }
  }, [open, panel])
}

export interface DialogProps {
  open: boolean
  onClose: () => void
  title?: ReactNode
  description?: ReactNode
  children?: ReactNode
  footer?: ReactNode
  size?: "sm" | "md" | "lg" | "xl"
  className?: string
}

const widths = { sm: "max-w-sm", md: "max-w-lg", lg: "max-w-2xl", xl: "max-w-4xl" }

export function Dialog({ open, onClose, title, description, children, footer, size = "md", className }: DialogProps) {
  const t = useT()
  const tn = useTn()
  const panel = useRef<HTMLDivElement>(null)
  const mounted = useMounted()
  useOverlayBehaviour(open, onClose, panel)
  if (!mounted) return null
  return createPortal(
    <AnimatePresence>
      {open && (
        <div className="fixed inset-0 z-[60] flex items-end justify-center p-0 sm:items-center sm:p-4">
          <motion.div
            className="absolute inset-0 bg-lagoon/50 backdrop-blur-[2px]"
            initial={{ opacity: 0 }}
            animate={{ opacity: 1 }}
            exit={{ opacity: 0 }}
            onClick={onClose}
          />
          <motion.div
            ref={panel}
            role="dialog"
            aria-modal="true"
            tabIndex={-1}
            initial={{ opacity: 0, y: 24, scale: 0.98 }}
            animate={{ opacity: 1, y: 0, scale: 1 }}
            exit={{ opacity: 0, y: 16, scale: 0.98 }}
            transition={{ type: "spring", stiffness: 420, damping: 34 }}
            className={cn(
              "relative flex max-h-[92dvh] w-full flex-col overflow-hidden rounded-t-2xl border border-border bg-surface shadow-float outline-none sm:rounded-2xl",
              widths[size],
              className,
            )}
          >
            {(title || description) && (
              <div className="flex items-start justify-between gap-4 border-b border-border px-5 py-4">
                <div className="min-w-0">
                  {title && <h2 className="text-lg font-semibold">{tn(title)}</h2>}
                  {description && <p className="mt-0.5 text-sm text-muted">{tn(description)}</p>}
                </div>
                <button onClick={onClose} aria-label={t("Close")} className="shrink-0 rounded-md p-1.5 text-muted hover:bg-surface-2 hover:text-fg pointer-coarse:-m-1.5 pointer-coarse:p-3">
                  <X className="size-4" />
                </button>
              </div>
            )}
            <div className="scrollbar-thin flex-1 overflow-y-auto px-5 py-4">{children}</div>
            {footer && (
              <div className="flex flex-wrap justify-end gap-2 border-t border-border bg-surface-2/40 px-5 pt-3 pb-[max(0.75rem,env(safe-area-inset-bottom))] sm:pb-3">
                {footer}
              </div>
            )}
          </motion.div>
        </div>
      )}
    </AnimatePresence>,
    document.body,
  )
}

export function Sheet({
  open,
  onClose,
  title,
  children,
  side = "right",
  className,
  footer,
}: {
  open: boolean
  onClose: () => void
  title?: ReactNode
  children: ReactNode
  side?: "left" | "right"
  className?: string
  footer?: ReactNode
}) {
  const t = useT()
  const tn = useTn()
  const panel = useRef<HTMLDivElement>(null)
  const mounted = useMounted()
  useOverlayBehaviour(open, onClose, panel)
  if (!mounted) return null
  const from = side === "right" ? "100%" : "-100%"
  return createPortal(
    <AnimatePresence>
      {open && (
        <div className="fixed inset-0 z-[60]">
          <motion.div
            className="absolute inset-0 bg-lagoon/50 backdrop-blur-[2px]"
            initial={{ opacity: 0 }}
            animate={{ opacity: 1 }}
            exit={{ opacity: 0 }}
            onClick={onClose}
          />
          <motion.div
            ref={panel}
            role="dialog"
            aria-modal="true"
            tabIndex={-1}
            initial={{ x: from }}
            animate={{ x: 0 }}
            exit={{ x: from }}
            transition={{ type: "spring", stiffness: 380, damping: 38 }}
            className={cn(
              "absolute top-0 flex h-full w-[min(440px,92vw)] flex-col bg-surface shadow-float outline-none",
              side === "right" ? "right-0 border-l" : "left-0 border-r",
              className,
            )}
          >
            {title && (
              <div className="flex items-center justify-between border-b border-border px-5 py-4">
                <h2 className="text-lg font-semibold">{tn(title)}</h2>
                <button onClick={onClose} aria-label={t("Close")} className="shrink-0 rounded-md p-1.5 text-muted hover:bg-surface-2 hover:text-fg pointer-coarse:-m-1.5 pointer-coarse:p-3">
                  <X className="size-4" />
                </button>
              </div>
            )}
            <div className="scrollbar-thin flex-1 overflow-y-auto">{children}</div>
            {footer && <div className="flex flex-wrap justify-end gap-2 border-t border-border px-5 pt-3 pb-[max(0.75rem,env(safe-area-inset-bottom))]">{footer}</div>}
          </motion.div>
        </div>
      )}
    </AnimatePresence>,
    document.body,
  )
}
