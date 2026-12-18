"use client"

/* eslint-disable @next/next/no-img-element */
import { useEffect, useMemo, useRef, useState } from "react"
import { useQuery, useQueryClient } from "@tanstack/react-query"
import { AnimatePresence, motion } from "framer-motion"
import {
  ArrowLeft, Check, CheckCheck, FileText, Info, MoreVertical, Paperclip, Pencil, Pin, PinOff, Plus, RefreshCw, Search, Send, Trash2, UsersRound,
} from "lucide-react"
import { toast } from "sonner"
import { Avatar } from "@/components/ui/avatar"
import { Button } from "@/components/ui/button"
import { Sheet } from "@/components/ui/dialog"
import { Input, Textarea } from "@/components/ui/input"
import { Menu } from "@/components/ui/menu"
import { Skeleton, SkeletonRows } from "@/components/ui/skeleton"
import { ResourceFormDialog } from "@/components/shared/resource-form"
import { EmptyState, ErrorState } from "@/components/shared/states"
import { confirm } from "@/components/shared/confirm"
import { GroupPanel } from "@/components/groups/group-panel"
import { groupsApi } from "@/api/groups.api"
import { useDebounce } from "@/hooks/use-debounce"
import { useMutate } from "@/hooks/use-mutate"
import { errorMessage } from "@/lib/http"
import { onRealtime } from "@/providers/realtime"
import { cn, formatTime, timeAgo } from "@/lib/utils"
import type { Group, Message } from "@/types/models"
import { T, useT } from "@/lib/i18n"

function GroupList({ selected, onSelect, onCreate }: { selected: string | null; onSelect: (g: Group) => void; onCreate: () => void }) {
  const [search, setSearch] = useState("")
  const t = useT()
  const q = useDebounce(search, 300)
  const list = useQuery({ queryKey: ["groups", "list", q], queryFn: () => groupsApi.list({ search: q || undefined, per_page: 100 }) })
  const sync = useMutate(() => groupsApi.sync(), { success: (r) => t("Synced {n} groups from WhatsApp", { n: r?.synced ?? 0 }), invalidate: [["groups"]] })
  const items = list.data?.items ?? []
  return (
    <div className="flex h-full flex-col">
      <div className="space-y-3 border-b border-border p-4">
        <div className="flex items-center justify-between">
          <h1 className="font-display text-xl font-semibold"><T>Groups</T></h1>
          <div className="flex gap-1">
            <Button variant="ghost" size="icon-sm" aria-label="Sync groups from WhatsApp" loading={sync.isPending} onClick={() => sync.mutate(undefined)}>
              {!sync.isPending && <RefreshCw />}
            </Button>
            <Button size="sm" aria-label="New group" onClick={onCreate}>
              <Plus /> New group
            </Button>
          </div>
        </div>
        <Input icon={<Search />} value={search} onChange={(e) => setSearch(e.target.value)} placeholder="Search groups" aria-label="Search groups" className="h-9" />
      </div>
      <div className="scrollbar-thin flex-1 overflow-y-auto">
        {list.isLoading ? (
          <SkeletonRows className="p-4" rows={8} />
        ) : list.error ? (
          <ErrorState error={list.error} onRetry={() => list.refetch()} />
        ) : items.length === 0 ? (
          <EmptyState
            compact
            icon={<UsersRound />}
            title={q ? "No groups match" : "No groups yet"}
            description={q ? undefined : "Create a WhatsApp group or sync the ones you already have."}
          />
        ) : (
          <ul className="p-2">
            {items.map((g, i) => (
              <motion.li key={g.id} initial={{ opacity: 0, x: -6 }} animate={{ opacity: 1, x: 0 }} transition={{ delay: Math.min(i * 0.02, 0.2) }}>
                <button
                  onClick={() => onSelect(g)}
                  className={cn(
                    "relative flex w-full items-center gap-3 rounded-xl px-3 py-2.5 text-left transition-colors",
                    selected === g.id ? "bg-primary-soft/60" : "hover:bg-surface-2",
                  )}
                >
                  <Avatar name={g.name} src={g.picture_url} size={40} />
                  <span className="min-w-0 flex-1">
                    <span className="flex items-center justify-between gap-2">
                      <span className="truncate text-sm font-medium">{g.name}</span>
                      <span className="shrink-0 text-[11px] text-muted">{timeAgo(g.last_message_at)}</span>
                    </span>
                    <span className="flex items-center justify-between gap-2">
                      <span className="truncate text-xs text-muted">{t("{n} participants", { n: g.participants_count ?? 0 })}</span>
                      {!!g.unread_count && <span className="rounded-full bg-primary px-1.5 text-[11px] font-semibold text-primary-fg">{g.unread_count}</span>}
                    </span>
                  </span>
                </button>
              </motion.li>
            ))}
          </ul>
        )}
      </div>
    </div>
  )
}

function Bubble({ m, onPin, pinned }: { m: Message; onPin: () => void; pinned: boolean }) {
  const out = m.direction === "out"
  const t = useT()
  return (
    <motion.div initial={{ opacity: 0, y: 8, scale: 0.98 }} animate={{ opacity: 1, y: 0, scale: 1 }} className={cn("group flex", out ? "justify-end" : "justify-start")}>
      <div className={cn("relative max-w-[78%] rounded-2xl px-3 py-2 text-sm shadow-soft", out ? "rounded-br-md bg-bubble-out" : "rounded-bl-md bg-bubble-in")}>
        {!out && m.sender?.name && <p className="mb-0.5 text-[11px] font-semibold text-accent">{m.sender.name}</p>}
        {m.media?.url && (m.type === "image" || m.media.mime_type?.startsWith("image/")) ? (
          <img src={m.media.url} alt={m.media.caption ?? t("Image")} className="mb-1 max-h-64 rounded-lg object-cover" />
        ) : m.media?.url ? (
          <a href={m.media.url} target="_blank" rel="noreferrer" className="mb-1 flex items-center gap-2 rounded-lg bg-surface-2/70 px-2.5 py-2 text-[13px]">
            <FileText className="size-4" /> {m.media.file_name ?? t("Attachment")}
          </a>
        ) : null}
        {(m.text ?? m.media?.caption) && <p className="whitespace-pre-wrap break-words">{m.text ?? m.media?.caption}</p>}
        {m.template && !m.text && <p className="italic text-muted">{t("Template:")} {m.template.name}</p>}
        <span className="mt-0.5 flex items-center justify-end gap-1 text-[10.5px] text-muted">
          {pinned && <Pin className="size-3" />}
          {formatTime(m.created_at)}
          {out && (m.status === "read" ? <CheckCheck className="size-3.5 text-info" /> : m.status === "delivered" ? <CheckCheck className="size-3.5" /> : <Check className="size-3.5" />)}
        </span>
        <button
          onClick={onPin}
          aria-label={t(pinned ? "Unpin message" : "Pin message")}
          className={cn(
            "absolute top-1/2 -translate-y-1/2 rounded-full border border-border bg-surface p-1.5 text-muted opacity-0 shadow-soft transition-opacity hover:text-fg focus:opacity-100 group-hover:opacity-100",
            out ? "-left-9" : "-right-9",
          )}
        >
          {pinned ? <PinOff className="size-3.5" /> : <Pin className="size-3.5" />}
        </button>
      </div>
    </motion.div>
  )
}

function Thread({ group, onBack, onInfo, onEdit, onDeleted }: { group: Group; onBack: () => void; onInfo: () => void; onEdit: () => void; onDeleted: () => void }) {
  const qc = useQueryClient()
  const key = ["groups", group.id, "messages"]
  const msgs = useQuery({ queryKey: key, queryFn: () => groupsApi.messages(group.id, { per_page: 100 }) })
  const pins = useQuery({ queryKey: ["groups", group.id, "pins"], queryFn: () => groupsApi.pins(group.id) })
  const [text, setText] = useState("")
  const [sending, setSending] = useState(false)
  const t = useT()
  const fileRef = useRef<HTMLInputElement>(null)
  const endRef = useRef<HTMLDivElement>(null)
  const pinnedIds = new Set((pins.data ?? []).map((p) => p.id))
  const remove = useMutate(() => groupsApi.remove(group.id), { success: "Group deleted", invalidate: [["groups"]], onSuccess: onDeleted })
  const togglePin = useMutate((m: Message) => (pinnedIds.has(m.id) ? groupsApi.unpin(group.id, m.id) : groupsApi.pin(group.id, m.id)), {
    invalidate: [["groups", group.id, "pins"]],
  })

  const ordered = useMemo(
    () => [...(msgs.data?.items ?? [])].sort((a, b) => new Date(a.created_at).getTime() - new Date(b.created_at).getTime()),
    [msgs.data],
  )

  useEffect(() => {
    endRef.current?.scrollIntoView({ behavior: "smooth", block: "end" })
  }, [ordered.length])

  const { refetch } = msgs
  useEffect(
    () =>
      onRealtime("message.created", (p) => {
        const payload = p as { group_id?: string; conversation_id?: string }
        if (payload?.group_id === group.id || payload?.conversation_id === group.id) void refetch()
      }),
    [group.id, refetch],
  )

  const send = async (e?: React.FormEvent) => {
    e?.preventDefault()
    const body = text.trim()
    if (!body) return
    setSending(true)
    try {
      await groupsApi.send(group.id, { text: body })
      setText("")
      qc.invalidateQueries({ queryKey: key })
    } catch (err) {
      toast.error(errorMessage(err))
    } finally {
      setSending(false)
    }
  }

  const sendFile = async (file?: File) => {
    if (!file) return
    setSending(true)
    try {
      await groupsApi.sendMedia(group.id, file, text.trim() || undefined)
      setText("")
      qc.invalidateQueries({ queryKey: key })
    } catch (err) {
      toast.error(errorMessage(err))
    } finally {
      setSending(false)
      if (fileRef.current) fileRef.current.value = ""
    }
  }

  return (
    <div className="flex h-full min-h-0 flex-col">
      <header className="flex items-center gap-3 border-b border-border bg-surface/80 px-4 py-3">
        <Button variant="ghost" size="icon-sm" className="md:hidden" aria-label="Back to groups" onClick={onBack}>
          <ArrowLeft />
        </Button>
        <Avatar name={group.name} src={group.picture_url} size={38} />
        <button className="min-w-0 flex-1 text-left" onClick={onInfo}>
          <p className="truncate font-medium">{group.name}</p>
          <p className="truncate text-xs text-muted">{group.description || t("{n} participants", { n: group.participants_count ?? 0 })}</p>
        </button>
        <Button variant="ghost" size="icon-sm" aria-label="Group info" onClick={onInfo}>
          <Info />
        </Button>
        <Menu
          trigger={(p) => (
            <Button variant="ghost" size="icon-sm" aria-label="Group actions" {...p}>
              <MoreVertical />
            </Button>
          )}
          items={[
            { label: "Edit group", icon: <Pencil />, onSelect: onEdit },
            {
              label: "Delete group",
              icon: <Trash2 />,
              danger: true,
              onSelect: async () => {
                if (await confirm({ title: t("Delete “{name}”?", { name: group.name }), description: "The group is removed for every participant.", danger: true, confirmLabel: "Delete" })) remove.mutate(undefined)
              },
            },
          ]}
        />
      </header>
      <AnimatePresence>
        {(pins.data?.length ?? 0) > 0 && (
          <motion.div initial={{ height: 0 }} animate={{ height: "auto" }} exit={{ height: 0 }} className="overflow-hidden border-b border-border bg-accent-soft/50">
            <div className="flex items-center gap-2 px-4 py-2 text-[13px]">
              <Pin className="size-3.5 shrink-0 text-accent" />
              <span className="truncate">{pins.data![0].text ?? pins.data![0].media?.file_name ?? t("Pinned message")}</span>
              {pins.data!.length > 1 && <span className="ml-auto shrink-0 text-xs text-muted">{t("+{n} more", { n: pins.data!.length - 1 })}</span>}
            </div>
          </motion.div>
        )}
      </AnimatePresence>
      <div className="chat-wall scrollbar-thin min-h-0 flex-1 space-y-2 overflow-y-auto px-4 py-4 sm:px-10">
        {msgs.isLoading ? (
          <div className="space-y-3">
            {[0, 1, 2, 3].map((i) => (
              <Skeleton key={i} className={cn("h-10 w-1/2 rounded-2xl", i % 2 ? "ml-auto" : "")} />
            ))}
          </div>
        ) : msgs.error ? (
          <ErrorState error={msgs.error} onRetry={() => msgs.refetch()} />
        ) : ordered.length === 0 ? (
          <EmptyState title="No messages yet" description="Say hello to the group." />
        ) : (
          ordered.map((m) => <Bubble key={m.id} m={m} pinned={pinnedIds.has(m.id)} onPin={() => togglePin.mutate(m)} />)
        )}
        <div ref={endRef} />
      </div>
      <form onSubmit={send} className="flex items-end gap-2 border-t border-border bg-surface p-3">
        <Button type="button" variant="ghost" size="icon" aria-label="Attach a file" onClick={() => fileRef.current?.click()} disabled={sending}>
          <Paperclip />
        </Button>
        <input ref={fileRef} type="file" hidden onChange={(e) => sendFile(e.target.files?.[0])} />
        <Textarea
          value={text}
          onChange={(e) => setText(e.target.value)}
          onKeyDown={(e) => {
            if (e.key === "Enter" && !e.shiftKey) {
              e.preventDefault()
              void send()
            }
          }}
          rows={1}
          placeholder={t("Message the group")}
          aria-label={t("Message")}
          className="max-h-40 min-h-10 resize-none py-2"
        />
        <Button type="submit" size="icon" aria-label="Send" loading={sending} disabled={!text.trim()}>
          {!sending && <Send />}
        </Button>
      </form>
    </div>
  )
}

export function GroupsView() {
  const qc = useQueryClient()
  const [selected, setSelected] = useState<Group | null>(null)
  const [info, setInfo] = useState(false)
  const [dialog, setDialog] = useState<"create" | "edit" | null>(null)
  const t = useT()

  return (
    <div className="flex min-h-0 flex-1" style={{ height: "calc(100dvh - 4rem)" }}>
      <aside className={cn("w-full shrink-0 border-r border-border bg-surface md:w-80", selected ? "hidden md:block" : "block")}>
        <GroupList selected={selected?.id ?? null} onSelect={setSelected} onCreate={() => setDialog("create")} />
      </aside>
      <section className={cn("min-w-0 flex-1", selected ? "block" : "hidden md:block")}>
        {selected ? (
          <Thread
            key={selected.id}
            group={selected}
            onBack={() => setSelected(null)}
            onInfo={() => setInfo(true)}
            onEdit={() => setDialog("edit")}
            onDeleted={() => setSelected(null)}
          />
        ) : (
          <div className="chat-wall flex h-full items-center justify-center">
            <EmptyState title="Pick a group" description="Choose a group on the left to read and reply, or create a new one." />
          </div>
        )}
      </section>
      <Sheet open={info && !!selected} onClose={() => setInfo(false)} title={selected?.name ?? "Group"}>
        {selected && <GroupPanel groupId={selected.id} />}
      </Sheet>
      <ResourceFormDialog
        open={!!dialog}
        onClose={() => setDialog(null)}
        title={dialog === "edit" ? "Edit group" : "New group"}
        submitLabel={dialog === "edit" ? "Save" : "Create group"}
        initial={dialog === "edit" && selected ? { name: selected.name, description: selected.description ?? "" } : null}
        fields={[
          { name: "name", label: "Group name", required: true, max: 100 },
          { name: "description", label: "Description", type: "textarea" },
          ...(dialog === "create"
            ? [{ name: "participants", label: "Participants", type: "chips" as const, placeholder: t("+15550102030 then Enter"), hint: "Numbers with their country code, like +919876543210. They are invited once WhatsApp creates the group; you can also share the invite link from Group info." }]
            : []),
        ]}
        onSubmit={async (v) => {
          try {
            if (dialog === "edit" && selected) {
              const g = await groupsApi.update(selected.id, { name: String(v.name), description: (v.description as string) ?? undefined })
              setSelected({ ...selected, ...(g ?? {}), name: String(v.name), description: (v.description as string) ?? null })
              toast.success(t("Group saved"))
            } else {
              const g = await groupsApi.create({
                name: String(v.name),
                description: (v.description as string) || undefined,
                // Keep the leading + so the API can read the country code.
                participants: ((v.participants as string[]) ?? []).map((p) => p.trim().replace(/[^\d+]/g, "")).filter(Boolean),
              })
              if (g?.id) setSelected(g)
              toast.success(t("Group created"))
            }
            qc.invalidateQueries({ queryKey: ["groups"] })
          } catch (e) {
            toast.error(errorMessage(e))
            throw e
          }
        }}
      />
    </div>
  )
}
