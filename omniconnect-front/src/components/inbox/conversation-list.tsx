"use client"

import { useEffect, useRef, useState } from "react"
import { useInfiniteQuery, useQuery } from "@tanstack/react-query"
import { AnimatePresence, motion } from "framer-motion"
import { Bot, MessageSquarePlus, Pin, Search, Star } from "lucide-react"
import { conversationsApi, type ConversationListParams } from "@/api/inbox.api"
import { usersApi } from "@/api/settings.api"
import { Avatar } from "@/components/ui/avatar"
import { Button } from "@/components/ui/button"
import { NewChatDialog } from "@/components/inbox/new-chat-dialog"
import { Input, Select } from "@/components/ui/input"
import { Tabs } from "@/components/ui/tabs"
import { SkeletonRows } from "@/components/ui/skeleton"
import { EmptyState, ErrorState } from "@/components/shared/states"
import { useDebounce } from "@/hooks/use-debounce"
import { CHANNELS, channelOf, type Channel } from "@/lib/channels"
import { T, useT } from "@/lib/i18n"
import { cn, timeAgo } from "@/lib/utils"
import { contactName, previewText } from "@/components/inbox/inbox-utils"
import type { Conversation } from "@/types/models"

export type Folder = "all" | "mine" | "unassigned"

export interface ListFilters {
  folder: Folder
  status: string
  search: string
  unread: boolean
  /** Only used in the "All" folder. */
  assignee: string
  /** "" = every channel. */
  channel: string
}

export function useConversationList(filters: ListFilters) {
  const search = useDebounce(filters.search, 300)
  const params: ConversationListParams = {
    folder: filters.folder === "mine" ? "assigned" : filters.folder,
    status: filters.status || undefined,
    channel: filters.channel || undefined,
    assignee_id: filters.folder === "all" ? filters.assignee || undefined : undefined,
    search: search || undefined,
    filter: [filters.unread ? "unread" : null, filters.folder === "mine" ? "mine" : null].filter(Boolean).join(",") || undefined,
    per_page: 25,
  }
  // Pages follow the API's cursor, so chats moving to the top in between are neither repeated nor skipped, and a
  // live refresh re-reads the loaded pages in order. Page numbers are the fallback for an API without cursors.
  return useInfiniteQuery({
    queryKey: ["conversations", params],
    queryFn: ({ pageParam }) => conversationsApi.list({ ...params, page: pageParam.page, cursor: pageParam.cursor }),
    initialPageParam: { page: 1 } as { page: number; cursor?: string },
    getNextPageParam: (last, all) =>
      last.pagination.next_cursor
        ? { page: all.length + 1, cursor: last.pagination.next_cursor }
        : last.pagination.next_cursor === undefined && last.pagination.page < last.pagination.total_pages
          ? { page: last.pagination.page + 1 }
          : undefined,
  })
}

/** The loaded pages as one list, each chat once (a chat can move between pages while they load). */
function uniqueById(pages: { items: Conversation[] }[] | undefined): Conversation[] {
  const seen = new Set<string>()
  const out: Conversation[] = []
  for (const c of pages?.flatMap((p) => p.items) ?? []) {
    if (seen.has(c.id)) continue
    seen.add(c.id)
    out.push(c)
  }
  return out
}

export function ConversationList({
  filters,
  onFilters,
  selectedId,
  onSelect,
}: {
  filters: ListFilters
  onFilters: (f: ListFilters) => void
  selectedId: string | null
  onSelect: (c: Conversation) => void
}) {
  const q = useConversationList(filters)
  const t = useT()
  const summary = useQuery({ queryKey: ["inbox-summary"], queryFn: conversationsApi.summary })
  const users = useQuery({ queryKey: ["users", "names"], queryFn: usersApi.names })
  const items = uniqueById(q.data?.pages)
  const sentinel = useRef<HTMLDivElement>(null)
  const [newChat, setNewChat] = useState(false)

  useEffect(() => {
    const el = sentinel.current
    if (!el) return
    const io = new IntersectionObserver((entries) => {
      if (entries[0]?.isIntersecting && q.hasNextPage && !q.isFetchingNextPage) void q.fetchNextPage()
    })
    io.observe(el)
    return () => io.disconnect()
  }, [q])

  const s = summary.data
  // Only channels this member may work on (the API leaves the others out); older APIs: channels with chats.
  const offered = s?.channel_tabs ?? (Object.keys(CHANNELS) as Channel[]).filter((c) => c === "whatsapp" || !!s?.channels?.[c]?.total)
  const channels = offered.filter((c) => c in CHANNELS).concat(filters.channel && !offered.includes(filters.channel as Channel) ? [filters.channel as Channel] : [])
  const unreadOn = (c: Channel) => s?.channels?.[c]?.unread || undefined
  return (
    <div className="flex h-full min-h-0 flex-col">
      <div className="space-y-3 border-b border-border p-3">
        <div className="flex items-center justify-between">
          <div className="flex items-center gap-2">
            <h1 className="text-lg font-semibold"><T>Inbox</T></h1>
            <Button size="sm" variant="secondary" onClick={() => setNewChat(true)}>
              <MessageSquarePlus /> New chat
            </Button>
          </div>
          <label className="-my-2 flex min-h-10 cursor-pointer items-center gap-1.5 text-xs text-muted">
            <input type="checkbox" className="accent-[var(--primary)]" checked={filters.unread} onChange={(e) => onFilters({ ...filters, unread: e.target.checked })} />
            <T>Unread only</T>
          </label>
        </div>
        <Tabs<Folder>
          size="sm"
          className="w-full"
          value={filters.folder}
          onChange={(folder) => onFilters({ ...filters, folder })}
          items={[
            { value: "all", label: "All", count: s?.all },
            { value: "mine", label: "Mine", count: s?.mine ?? s?.assigned },
            { value: "unassigned", label: "Unassigned", count: s?.unassigned },
          ]}
        />
        <Input icon={<Search />} placeholder="Name or number" value={filters.search} onChange={(e) => onFilters({ ...filters, search: e.target.value })} className="h-9" aria-label="Search conversations" />
        <div className="flex flex-wrap gap-2">
          {filters.folder === "all" && (
            <div className="min-w-0 flex-1">
              <Select value={filters.assignee} onChange={(e) => onFilters({ ...filters, assignee: e.target.value })} className="h-9 w-full" aria-label={t("Assigned to")}>
                <option value="">Anyone</option>
                {(users.data ?? []).map((u) => (
                  <option key={u.id} value={u.id}>
                    {u.name}
                  </option>
                ))}
              </Select>
            </div>
          )}
          <div className="min-w-0 flex-1">
            <Select value={filters.status} onChange={(e) => onFilters({ ...filters, status: e.target.value })} className="h-9 w-full" aria-label={t("Status")}>
              <option value="">Any status</option>
              <option value="open">Open</option>
              <option value="pending">Pending</option>
              <option value="solved">Solved</option>
              <option value="blocked">Blocked</option>
            </Select>
          </div>
        </div>
        {/* Channel tabs, once there is more than one channel to choose from. The count is unread chats. */}
        {(channels.length > 1 || !!filters.channel) && (
          <Tabs<string>
            size="sm"
            className="w-full"
            value={filters.channel}
            onChange={(channel) => onFilters({ ...filters, channel })}
            items={[{ value: "", label: t("All channels") }, ...channels.map((c) => ({ value: c, label: t(CHANNELS[c].label), count: unreadOn(c) }))]}
          />
        )}
      </div>
      <div className="scrollbar-thin min-h-0 flex-1 overflow-y-auto">
        {q.isLoading ? (
          <SkeletonRows rows={8} className="p-4" />
        ) : q.error ? (
          <ErrorState error={q.error} onRetry={() => q.refetch()} />
        ) : items.length === 0 ? (
          <EmptyState
            title={filters.search || filters.assignee || filters.channel ? "No conversations match" : "Inbox zero"}
            description={filters.search ? "Try a name or the last digits of the number." : "New messages land here the moment they arrive."}
          />
        ) : (
          <ul className="p-1.5">
            <AnimatePresence initial={false}>
              {items.map((c) => (
                <motion.li key={c.id} layout="position" initial={{ opacity: 0, y: 6 }} animate={{ opacity: 1, y: 0 }} exit={{ opacity: 0 }}>
                  <ConversationRow c={c} active={c.id === selectedId} onClick={() => onSelect(c)} />
                </motion.li>
              ))}
            </AnimatePresence>
            <div ref={sentinel} className="h-6" />
            {q.isFetchingNextPage && <SkeletonRows rows={2} className="p-3" />}
          </ul>
        )}
      </div>
      <NewChatDialog
        open={newChat}
        onClose={() => setNewChat(false)}
        onStarted={(c) => {
          setNewChat(false)
          onSelect(c)
        }}
      />
    </div>
  )
}

function ConversationRow({ c, active, onClick }: { c: Conversation; active: boolean; onClick: () => void }) {
  const unread = c.unread_count > 0
  const channel = channelOf(c)
  const ChannelIcon = CHANNELS[channel].icon
  return (
    <button
      onClick={onClick}
      className={cn(
        "relative flex w-full gap-3 rounded-xl px-2.5 py-2.5 text-left transition-colors",
        active ? "bg-primary-soft/70" : "hover:bg-surface-2",
      )}
    >
      {active && <motion.span layoutId="conv-active" className="absolute left-0 top-3 h-8 w-[3px] rounded-r-full bg-primary" />}
      <span className="relative">
        <Avatar name={contactName(c)} size={42} />
        {c.is_bot_active && (
          <span className="absolute -bottom-0.5 -right-0.5 flex size-4 items-center justify-center rounded-full bg-accent text-white ring-2 ring-surface">
            <Bot className="size-2.5" />
          </span>
        )}
      </span>
      <span className="min-w-0 flex-1">
        <span className="flex items-center gap-1.5">
          <span className={cn("flex-1 truncate text-sm", unread ? "font-semibold" : "font-medium")}>{contactName(c)}</span>
          {channel !== "whatsapp" && <ChannelIcon className="size-3 shrink-0 text-muted" aria-label={CHANNELS[channel].label} />}
          {c.is_pinned && <Pin className="size-3 text-muted" />}
          {c.is_favorite && <Star className="size-3 fill-warning text-warning" />}
          <span className={cn("shrink-0 text-[11px]", unread ? "text-primary" : "text-muted")}>{timeAgo(c.last_message?.created_at ?? c.updated_at)}</span>
        </span>
        <span className="mt-0.5 flex items-center gap-2">
          <span className={cn("flex-1 truncate text-[13px]", unread ? "text-fg" : "text-muted")}>
            {c.last_message?.direction === "out" && <span className="text-muted"><T>You:</T> </span>}
            {previewText(c.last_message)}
          </span>
          {unread && (
            <motion.span initial={{ scale: 0 }} animate={{ scale: 1 }} className="min-w-5 rounded-full bg-primary px-1.5 text-center text-[11px] font-semibold text-primary-fg">
              {c.unread_count}
            </motion.span>
          )}
        </span>
        {(c.tags?.length > 0 || c.assignee_name) && (
          <span className="mt-1.5 flex flex-wrap items-center gap-1">
            {c.assignee_name && <span className="rounded bg-surface-2 px-1.5 py-px text-[10.5px] text-muted">{c.assignee_name}</span>}
            {c.tags.slice(0, 2).map((t) => (
              <span key={t} className="rounded bg-accent-soft px-1.5 py-px text-[10.5px] text-accent">
                {t}
              </span>
            ))}
          </span>
        )}
      </span>
    </button>
  )
}
