"use client"

import { useState } from "react"
import { usePathname, useRouter, useSearchParams } from "next/navigation"
import { useQuery } from "@tanstack/react-query"
import { AnimatePresence, motion } from "framer-motion"
import { MessagesSquare } from "lucide-react"
import { conversationsApi } from "@/api/inbox.api"
import { ConversationList, type ListFilters } from "@/components/inbox/conversation-list"
import { ChatThread } from "@/components/inbox/chat-thread"
import { DetailsPanel } from "@/components/inbox/details-panel"
import { EmptyState, ErrorState } from "@/components/shared/states"
import { SkeletonRows } from "@/components/ui/skeleton"
import { Sheet } from "@/components/ui/dialog"
import { cn } from "@/lib/utils"
import type { Conversation } from "@/types/models"

export function InboxView() {
  const router = useRouter()
  const pathname = usePathname()
  const params = useSearchParams()
  // `?conversation=` is the older link format (notifications and e-mails already sent).
  const selectedId = params.get("c") ?? params.get("conversation")
  const [filters, setFilters] = useState<ListFilters>({ folder: "all", status: "open", search: "", unread: false, assignee: "", channel: "" })
  const [panel, setPanel] = useState(true)
  // Below lg the details column has no room; it opens as a sheet instead.
  const [detailsSheet, setDetailsSheet] = useState(false)
  const togglePanel = () => {
    if (window.matchMedia("(min-width: 1024px)").matches) setPanel((p) => !p)
    else setDetailsSheet(true)
  }

  const conv = useQuery({
    queryKey: ["conversation", selectedId],
    queryFn: () => conversationsApi.get(selectedId!),
    enabled: !!selectedId,
  })

  const select = (c: Conversation | null) => {
    const sp = new URLSearchParams(params.toString())
    sp.delete("conversation")
    if (c) sp.set("c", c.id)
    else sp.delete("c")
    router.replace(`${pathname}?${sp.toString()}`, { scroll: false })
  }

  return (
    <div className="flex h-[calc(100dvh-4rem)] min-h-0 overflow-hidden border-t border-border/0">
      <aside className={cn("w-full shrink-0 border-r border-border bg-surface md:w-[340px]", selectedId && "hidden md:block")}>
        <ConversationList filters={filters} onFilters={setFilters} selectedId={selectedId} onSelect={select} />
      </aside>
      <section className={cn("min-w-0 flex-1", !selectedId && "hidden md:block")}>
        {!selectedId ? (
          <div className="chat-wall flex h-full items-center justify-center">
            <EmptyState
              icon={<MessagesSquare />}
              title="Pick a conversation"
              description="Choose a chat on the left. Replies, notes and assignments update for your whole team in real time."
            />
          </div>
        ) : conv.isLoading ? (
          <SkeletonRows rows={6} className="p-6" />
        ) : conv.error ? (
          <ErrorState error={conv.error} onRetry={() => conv.refetch()} />
        ) : conv.data ? (
          <ChatThread key={conv.data.id} conversation={conv.data} onBack={() => select(null)} onTogglePanel={togglePanel} />
        ) : null}
      </section>
      <AnimatePresence initial={false}>
        {selectedId && conv.data && panel && (
          <motion.aside
            initial={{ width: 0, opacity: 0 }}
            animate={{ width: 320, opacity: 1 }}
            exit={{ width: 0, opacity: 0 }}
            transition={{ type: "spring", stiffness: 340, damping: 36 }}
            className="hidden shrink-0 overflow-hidden border-l border-border lg:block"
          >
            <div className="h-full w-[320px]">
              <DetailsPanel conversation={conv.data} />
            </div>
          </motion.aside>
        )}
      </AnimatePresence>
      <Sheet open={detailsSheet && !!conv.data} onClose={() => setDetailsSheet(false)} title="Contact details" className="lg:hidden">
        {conv.data && <DetailsPanel conversation={conv.data} />}
      </Sheet>
    </div>
  )
}
