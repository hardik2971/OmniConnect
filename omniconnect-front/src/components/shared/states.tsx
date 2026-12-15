"use client"

import { motion } from "framer-motion"
import { AlertTriangle, RefreshCw } from "lucide-react"
import { Button } from "@/components/ui/button"
import { errorMessage } from "@/lib/http"
import { useT, useTn } from "@/lib/i18n"
import { cn } from "@/lib/utils"

/** Three chat bubbles that drift in — the OmniConnect empty-state mark. */
function BubblesArt() {
  return (
    <div className="relative h-24 w-32" aria-hidden>
      <motion.div
        className="absolute left-0 top-2 h-9 w-20 rounded-2xl rounded-bl-sm border border-border bg-surface shadow-soft"
        initial={{ opacity: 0, x: -12 }}
        animate={{ opacity: 1, x: 0, y: [0, -3, 0] }}
        transition={{ opacity: { duration: 0.4 }, x: { duration: 0.4 }, y: { duration: 4, repeat: Infinity, ease: "easeInOut" } }}
      >
        <div className="m-3 h-1.5 w-12 rounded-full bg-surface-2" />
      </motion.div>
      <motion.div
        className="absolute right-0 top-10 h-9 w-24 rounded-2xl rounded-br-sm bg-primary/90 shadow-lift"
        initial={{ opacity: 0, x: 12 }}
        animate={{ opacity: 1, x: 0, y: [0, 3, 0] }}
        transition={{ opacity: { duration: 0.4, delay: 0.15 }, x: { duration: 0.4, delay: 0.15 }, y: { duration: 5, repeat: Infinity, ease: "easeInOut" } }}
      >
        <div className="m-3 h-1.5 w-14 rounded-full bg-white/50" />
      </motion.div>
      <motion.div
        className="absolute bottom-0 left-6 flex h-6 items-center gap-1 rounded-full bg-accent-soft px-2.5"
        initial={{ opacity: 0, scale: 0.6 }}
        animate={{ opacity: 1, scale: 1 }}
        transition={{ delay: 0.3, type: "spring" }}
      >
        {[0, 1, 2].map((i) => (
          <motion.span
            key={i}
            className="size-1.5 rounded-full bg-accent"
            animate={{ opacity: [0.3, 1, 0.3] }}
            transition={{ duration: 1.2, repeat: Infinity, delay: i * 0.2 }}
          />
        ))}
      </motion.div>
    </div>
  )
}

export function EmptyState({
  title,
  description,
  action,
  icon,
  className,
  compact,
}: {
  title: string
  description?: React.ReactNode
  action?: React.ReactNode
  icon?: React.ReactNode
  className?: string
  compact?: boolean
}) {
  const t = useT()
  const tn = useTn()
  return (
    <motion.div
      initial={{ opacity: 0 }}
      animate={{ opacity: 1 }}
      className={cn("flex flex-col items-center justify-center text-center", compact ? "gap-2 py-8" : "gap-3 py-14", className)}
    >
      {icon ? (
        <motion.div
          initial={{ scale: 0.8, opacity: 0 }}
          animate={{ scale: 1, opacity: 1 }}
          transition={{ type: "spring", stiffness: 300, damping: 18 }}
          className="flex size-12 items-center justify-center rounded-2xl bg-primary-soft text-primary [&_svg]:size-6"
        >
          {icon}
        </motion.div>
      ) : (
        !compact && <BubblesArt />
      )}
      <div>
        <p className="font-display text-base font-semibold text-fg">{t(title)}</p>
        {description && <p className="mx-auto mt-1 max-w-sm text-sm text-muted">{tn(description)}</p>}
      </div>
      {action && <div className="mt-1">{action}</div>}
    </motion.div>
  )
}

export function ErrorState({ error, onRetry, className }: { error: unknown; onRetry?: () => void; className?: string }) {
  const t = useT()
  return (
    <div className={cn("flex flex-col items-center justify-center gap-3 py-12 text-center", className)} role="alert">
      <div className="flex size-11 items-center justify-center rounded-2xl bg-danger-soft text-danger">
        <AlertTriangle className="size-5" />
      </div>
      <div>
        <p className="font-medium text-fg">{t("This didn't load")}</p>
        <p className="mx-auto mt-1 max-w-sm text-sm text-muted">{t(errorMessage(error))}</p>
      </div>
      {onRetry && (
        <Button variant="outline" size="sm" onClick={onRetry}>
          <RefreshCw /> Try again
        </Button>
      )}
    </div>
  )
}
