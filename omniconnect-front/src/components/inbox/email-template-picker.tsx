"use client"

import { useState } from "react"
import Link from "next/link"
import { useQuery, useQueryClient } from "@tanstack/react-query"
import { Mail, Search } from "lucide-react"
import { toast } from "sonner"
import { emailTemplatesApi } from "@/api/email.api"
import { Button, buttonClass } from "@/components/ui/button"
import { Dialog } from "@/components/ui/dialog"
import { Input } from "@/components/ui/input"
import { SkeletonRows } from "@/components/ui/skeleton"
import { EmptyState, ErrorState } from "@/components/shared/states"
import { useDebounce } from "@/hooks/use-debounce"
import { errorMessage } from "@/lib/http"
import { T, translate } from "@/lib/i18n"
import { timeAgo } from "@/lib/utils"

/** Sends an email template, filled in for the customer, into an email chat. */
export function EmailTemplatePicker({ conversationId, onClose }: { conversationId: string; onClose: () => void }) {
  const qc = useQueryClient()
  const [search, setSearch] = useState("")
  const s = useDebounce(search, 300)
  const [sending, setSending] = useState<string | null>(null)
  const list = useQuery({ queryKey: ["email-templates", "picker", s], queryFn: () => emailTemplatesApi.list({ search: s || undefined, per_page: 50 }) })
  const send = async (id: string) => {
    setSending(id)
    try {
      const m = await emailTemplatesApi.send(id, conversationId)
      if (m.status === "failed") toast.error(m.error?.message ?? translate("The email could not be sent."))
      else toast.success(translate("Email sent"))
      qc.invalidateQueries({ queryKey: ["messages", conversationId] })
      onClose()
    } catch (e) {
      toast.error(errorMessage(e))
    } finally {
      setSending(null)
    }
  }
  const items = list.data?.items ?? []
  return (
    <Dialog open onClose={onClose} title="Send an email template" description="Merge tags such as {{first_name}} are filled in for this customer.">
      <div className="rounded-xl border border-border">
        <div className="border-b border-border p-2">
          <Input icon={<Search />} value={search} onChange={(e) => setSearch(e.target.value)} placeholder="Search email templates" aria-label="Search email templates" className="h-9" data-autofocus />
        </div>
        <ul className="scrollbar-thin max-h-80 overflow-y-auto p-1">
          {list.isLoading && <SkeletonRows rows={3} className="p-2" />}
          {list.error && <ErrorState error={list.error} onRetry={() => list.refetch()} className="py-4" />}
          {list.isSuccess && !items.length && (
            <EmptyState
              compact
              title="No email templates yet"
              description="Build one with blocks: title, text, picture, button."
              action={
                <Link href="/campaigns/templates/email/edit" className={buttonClass("outline", "sm")}>
                  <T>New email template</T>
                </Link>
              }
            />
          )}
          {items.map((t) => (
            <li key={t.id} className="flex items-center gap-3 rounded-lg px-2 py-1.5 hover:bg-surface-2">
              <Mail className="size-4 shrink-0 text-muted" aria-hidden />
              <span className="min-w-0 flex-1">
                <span className="block truncate text-sm font-medium">{t.name}</span>
                <span className="block truncate text-xs text-muted">
                  {t.subject} · {timeAgo(t.updated_at)}
                </span>
              </span>
              <Button size="sm" loading={sending === t.id} disabled={!!sending} onClick={() => send(t.id)}>
                Send
              </Button>
            </li>
          ))}
        </ul>
      </div>
    </Dialog>
  )
}
