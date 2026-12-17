"use client"

import { useState } from "react"
import { useQuery } from "@tanstack/react-query"
import { Mail, Maximize2 } from "lucide-react"
import { emailChannelApi } from "@/api/email.api"
import { Badge } from "@/components/ui/badge"
import { Dialog } from "@/components/ui/dialog"
import { Skeleton } from "@/components/ui/skeleton"
import { ErrorState } from "@/components/shared/states"
import { useT } from "@/lib/i18n"
import type { Message } from "@/types/models"

/**
 * The email as it was designed. The HTML was cleaned on the server; it is also shown in a frame with scripts, forms and
 * same-origin access off, so nothing in it can run or reach the app. Links open in a new tab.
 */
function EmailView({ m, onClose }: { m: Message; onClose: () => void }) {
  const q = useQuery({ queryKey: ["email-html", m.id], queryFn: () => emailChannelApi.html(m.id) })
  const doc = q.data ? `<!DOCTYPE html><html><head><meta charset="utf-8"><base target="_blank"></head><body style="margin:0;font-family:sans-serif">${q.data.html}</body></html>` : ""
  return (
    <Dialog open onClose={onClose} title={m.email?.subject || "Email"} description={m.email?.from} size="xl">
      {q.isLoading ? (
        <Skeleton className="h-96" />
      ) : q.error ? (
        <ErrorState error={q.error} onRetry={() => q.refetch()} />
      ) : (
        <iframe title={m.email?.subject || "Email"} sandbox="allow-popups allow-popups-to-escape-sandbox" srcDoc={doc} className="h-[65vh] w-full rounded-xl border border-border bg-surface" />
      )}
    </Dialog>
  )
}

/** Subject line above an email in the chat, with a button to see the email's own layout. */
export function EmailHeader({ m }: { m: Message }) {
  const t = useT()
  const [open, setOpen] = useState(false)
  const e = m.email
  if (!e || e.attachment) return null
  return (
    <div className="mb-1.5 border-b border-black/10 pb-1.5 dark:border-white/10">
      <p className="flex items-start gap-1.5 text-[13px] font-semibold">
        <Mail className="mt-0.5 size-3.5 shrink-0 text-muted" aria-hidden />
        <span className="min-w-0 break-words">{e.subject || t("(no subject)")}</span>
      </p>
      {(e.automated || e.has_html || (e.cc?.length ?? 0) > 0) && (
        <div className="mt-1 flex flex-wrap items-center gap-1.5 text-[11px] text-muted">
          {e.automated && <Badge tone="warning">{t("Automatic email")}</Badge>}
          {e.cc && e.cc.length > 0 && <span className="truncate">{t("Copy to {list}", { list: e.cc.join(", ") })}</span>}
          {e.has_html && (
            <button type="button" onClick={() => setOpen(true)} className="inline-flex items-center gap-1 font-medium text-primary hover:underline">
              <Maximize2 className="size-3" /> {t("View email")}
            </button>
          )}
        </div>
      )}
      {open && <EmailView m={m} onClose={() => setOpen(false)} />}
    </div>
  )
}
