"use client"

import { useEffect, useState } from "react"
import { useRouter } from "next/navigation"
import { AnimatePresence, motion } from "framer-motion"
import {
  AtSign, Bell, CheckCheck, ChevronLeft, ChevronRight, CreditCard, Megaphone, MessageSquare, PhoneMissed, Trash2, UserPlus, X,
} from "lucide-react"
import { Button } from "@/components/ui/button"
import { Skeleton } from "@/components/ui/skeleton"
import { Tabs } from "@/components/ui/tabs"
import { PageHeader } from "@/components/shared/page-header"
import { EmptyState, ErrorState } from "@/components/shared/states"
import { confirm } from "@/components/shared/confirm"
import { notificationsApi } from "@/api/settings.api"
import { useList } from "@/hooks/use-list"
import { useMutate } from "@/hooks/use-mutate"
import { onRealtime } from "@/providers/realtime"
import { cn, timeAgo } from "@/lib/utils"
import { useT } from "@/lib/i18n"
import type { NotificationItem } from "@/types/models"

function iconFor(type: string) {
  const t = type.toLowerCase()
  if (t.includes("assign")) return <UserPlus />
  if (t.includes("mention")) return <AtSign />
  if (t.includes("campaign")) return <Megaphone />
  if (t.includes("call")) return <PhoneMissed />
  if (t.includes("order") || t.includes("payment")) return <CreditCard />
  if (t.includes("message") || t.includes("conversation")) return <MessageSquare />
  return <Bell />
}

export function NotificationsView() {
  const router = useRouter()
  const t = useT()
  const [filter, setFilter] = useState<"all" | "unread">("all")
  const list = useList<NotificationItem>(["notifications", "page"], (p) => notificationsApi.list(p), {
    filters: { unread: filter === "unread" ? true : undefined },
  })
  const keys = [["notifications"]]
  const readAll = useMutate(() => notificationsApi.readAll(), { success: "All caught up", invalidate: keys })
  const clear = useMutate(() => notificationsApi.clear(), { success: "Notifications cleared", invalidate: keys })
  const markRead = useMutate((id: string) => notificationsApi.read([id]), { invalidate: keys, silent: true })
  const markUnread = useMutate((id: string) => notificationsApi.update(id, { read: false }), { invalidate: keys })
  const remove = useMutate((id: string) => notificationsApi.remove(id), { invalidate: keys })

  const { refetch } = list
  useEffect(() => onRealtime("notification.created", () => void refetch()), [refetch])

  const open = (n: NotificationItem) => {
    if (!n.read_at) markRead.mutate(n.id)
    if (n.link) router.push(n.link)
  }

  const p = list.pagination
  return (
    <>
      <PageHeader
        title="Notifications"
        description="Assignments, mentions and activity that needs your attention."
        actions={
          <>
            <Button variant="outline" loading={readAll.isPending} onClick={() => readAll.mutate(undefined)}>
              <CheckCheck /> Mark all as read
            </Button>
            <Button
              variant="ghost"
              onClick={async () => {
                if (await confirm({ title: "Clear every notification?", danger: true, confirmLabel: "Clear all" })) clear.mutate(undefined)
              }}
            >
              <Trash2 /> Clear all
            </Button>
          </>
        }
      />
      <Tabs<"all" | "unread">
        className="mb-4"
        value={filter}
        onChange={(v) => {
          setFilter(v)
          list.setPage(1)
        }}
        items={[
          { value: "all", label: "All" },
          { value: "unread", label: "Unread" },
        ]}
      />
      <div className="overflow-hidden rounded-[var(--radius-lg)] border border-border bg-surface shadow-soft">
        {list.isLoading ? (
          <div className="space-y-4 p-5">
            {Array.from({ length: 6 }).map((_, i) => (
              <div key={i} className="flex gap-3">
                <Skeleton className="size-9 rounded-xl" />
                <div className="flex-1 space-y-2">
                  <Skeleton className="h-3.5 w-1/3" />
                  <Skeleton className="h-3 w-2/3" />
                </div>
              </div>
            ))}
          </div>
        ) : list.error ? (
          <ErrorState error={list.error} onRetry={() => list.refetch()} />
        ) : list.items.length === 0 ? (
          <EmptyState
            title={filter === "unread" ? "You're all caught up" : "No notifications yet"}
            description={filter === "unread" ? "New alerts will show up here as they happen." : "When something needs you, like a new assignment, it lands here."}
          />
        ) : (
          <ul className="divide-y divide-border">
            <AnimatePresence initial={false}>
              {list.items.map((n, i) => (
                <motion.li
                  key={n.id}
                  layout
                  initial={{ opacity: 0, y: 6 }}
                  animate={{ opacity: 1, y: 0, transition: { delay: Math.min(i * 0.03, 0.3) } }}
                  exit={{ opacity: 0, x: 40, height: 0 }}
                  className={cn("group relative flex items-start gap-3 px-5 py-4 transition-colors hover:bg-surface-2/50", !n.read_at && "bg-primary-soft/25")}
                >
                  {!n.read_at && <span className="absolute left-0 top-0 h-full w-[3px] bg-primary" />}
                  <span
                    className={cn(
                      "flex size-9 shrink-0 items-center justify-center rounded-xl [&_svg]:size-4",
                      n.read_at ? "bg-surface-2 text-muted" : "bg-primary-soft text-primary-strong",
                    )}
                  >
                    {iconFor(n.type)}
                  </span>
                  <button className="min-w-0 flex-1 text-left" onClick={() => open(n)}>
                    <p className={cn("text-sm", n.read_at ? "text-fg" : "font-semibold")}>{t(n.title)}</p>
                    {n.body && <p className="mt-0.5 line-clamp-2 text-sm text-muted">{t(n.body)}</p>}
                    <p className="mt-1 text-xs text-muted">{timeAgo(n.created_at)}</p>
                  </button>
                  <div className="flex shrink-0 gap-1 opacity-100 sm:opacity-0 sm:transition-opacity sm:group-hover:opacity-100 sm:group-focus-within:opacity-100">
                    <Button
                      variant="ghost"
                      size="icon-sm"
                      aria-label={n.read_at ? "Mark as unread" : "Mark as read"}
                      onClick={() => (n.read_at ? markUnread.mutate(n.id) : markRead.mutate(n.id))}
                    >
                      <CheckCheck />
                    </Button>
                    <Button variant="ghost" size="icon-sm" aria-label="Delete notification" onClick={() => remove.mutate(n.id)}>
                      <X />
                    </Button>
                  </div>
                </motion.li>
              ))}
            </AnimatePresence>
          </ul>
        )}
        {p && p.total_pages > 1 && (
          <div className="flex items-center justify-between border-t border-border px-5 py-2.5 text-[13px] text-muted">
            <span>
              {t("Page {page} of {pages}", { page: p.page, pages: p.total_pages })}
            </span>
            <div className="flex gap-1">
              <Button variant="outline" size="icon-sm" aria-label="Previous page" disabled={p.page <= 1} onClick={() => list.setPage(p.page - 1)}>
                <ChevronLeft />
              </Button>
              <Button variant="outline" size="icon-sm" aria-label="Next page" disabled={p.page >= p.total_pages} onClick={() => list.setPage(p.page + 1)}>
                <ChevronRight />
              </Button>
            </div>
          </div>
        )}
      </div>
    </>
  )
}
