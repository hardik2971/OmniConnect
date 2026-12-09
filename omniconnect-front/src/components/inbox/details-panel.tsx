"use client"

import { useState } from "react"
import Link from "next/link"
import { useQuery, useQueryClient } from "@tanstack/react-query"
import { RefreshCw, Sparkles, StickyNote, Trash2, UserRound } from "lucide-react"
import { conversationNotesApi, conversationsApi, conversationTagsApi } from "@/api/inbox.api"
import { usersApi, teamsApi } from "@/api/settings.api"
import { Avatar } from "@/components/ui/avatar"
import { Button } from "@/components/ui/button"
import { Select, Textarea } from "@/components/ui/input"
import { Skeleton } from "@/components/ui/skeleton"
import { StatusBadge } from "@/components/ui/badge"
import { ChipInput } from "@/components/shared/chip-input"
import { useMutate } from "@/hooks/use-mutate"
import { AI_NOT_CONFIGURED, isAiUnavailable } from "@/hooks/use-ai-status"
import { useAiEnabled } from "@/hooks/use-ai-enabled"
import { errorMessage } from "@/lib/http"
import { contactName, contactPhone } from "@/components/inbox/inbox-utils"
import { formatDate, timeAgo } from "@/lib/utils"
import type { Conversation } from "@/types/models"

function Section({ title, children, action }: { title: string; children: React.ReactNode; action?: React.ReactNode }) {
  return (
    <section className="border-b border-border px-4 py-4">
      <div className="mb-2.5 flex items-center justify-between">
        <h3 className="font-sans text-[13px] font-semibold text-fg">{title}</h3>
        {action}
      </div>
      {children}
    </section>
  )
}

export function DetailsPanel({ conversation }: { conversation: Conversation }) {
  const id = conversation.id
  const [note, setNote] = useState("")
  const users = useQuery({ queryKey: ["users", "names"], queryFn: usersApi.names })
  const teams = useQuery({ queryKey: ["teams", "names"], queryFn: teamsApi.names })
  const tagOptions = useQuery({ queryKey: ["conversation-tags", "all"], queryFn: () => conversationTagsApi.list({ per_page: 100 }) })
  const notes = useQuery({ queryKey: ["notes", id], queryFn: () => conversationNotesApi.forConversation(id) })
  const qc = useQueryClient()
  // Hidden when no AI provider is configured on the server (from /auth/me features).
  const aiEnabled = useAiEnabled()
  const summary = useQuery({ queryKey: ["ai-summary", id], queryFn: () => conversationsApi.aiSummary(id), enabled: false, retry: false })

  const inv = [["conversations"], ["inbox-summary"]]
  const assign = useMutate((b: { assignee_id: string | null; team_id?: string | null }) => conversationsApi.assign(id, b), {
    success: "Assignment updated",
    invalidate: inv,
  })
  const setTags = useMutate((tags: string[]) => conversationsApi.setTags(id, tags), { invalidate: inv })
  const addNote = useMutate((body: string) => conversationNotesApi.create({ conversation_id: id, body }), {
    invalidate: [["notes", id]],
    onSuccess: () => setNote(""),
  })
  const delNote = useMutate((nid: string) => conversationNotesApi.remove(nid), { invalidate: [["notes", id]] })
  // The summary query is manual (enabled: false), so write the fresh summary straight into its cache.
  const regen = useMutate(() => conversationsApi.regenerateAiSummary(id), { onSuccess: (d) => qc.setQueryData(["ai-summary", id], d) })

  return (
    <div className="scrollbar-thin h-full overflow-y-auto bg-surface">
      <div className="flex flex-col items-center gap-2 border-b border-border px-4 py-6 text-center">
        <Avatar name={contactName(conversation)} size={64} />
        <div>
          <p className="font-display text-lg font-semibold">{contactName(conversation)}</p>
          <p className="text-sm text-muted">{contactPhone(conversation)}</p>
        </div>
        <div className="flex gap-1.5">
          <StatusBadge status={conversation.status} />
          {conversation.contact?.source && <span className="rounded-full bg-surface-2 px-2 py-0.5 text-xs text-muted">{conversation.contact.source}</span>}
        </div>
        {conversation.contact_id && (
          <Link href={`/contacts?id=${conversation.contact_id}`} className="text-xs font-medium text-primary hover:underline">
            <UserRound className="mr-1 inline size-3" /> Open contact
          </Link>
        )}
      </div>

      <Section title="Assignment">
        <div className="space-y-2">
          <Select
            aria-label="Assign to agent"
            value={conversation.assignee_id ?? ""}
            onChange={(e) => assign.mutate({ assignee_id: e.target.value || null, team_id: conversation.team_id })}
            className="h-9"
          >
            <option value="">Unassigned</option>
            {users.data?.map((u) => (
              <option key={u.id} value={u.id}>
                {u.name}
              </option>
            ))}
          </Select>
          <Select
            aria-label="Assign to team"
            value={conversation.team_id ?? ""}
            onChange={(e) => assign.mutate({ assignee_id: conversation.assignee_id, team_id: e.target.value || null })}
            className="h-9"
          >
            <option value="">No team</option>
            {teams.data?.map((t) => (
              <option key={t.id} value={t.id}>
                {t.name}
              </option>
            ))}
          </Select>
        </div>
      </Section>

      <Section title="Tags">
        <ChipInput
          value={conversation.tags ?? []}
          onChange={(tags) => setTags.mutate(tags)}
          placeholder="Add a tag"
          suggestions={tagOptions.data?.items.map((t) => t.name)}
        />
      </Section>

      {aiEnabled && (
      <Section
        title="AI summary"
        action={
          summary.data ? (
            <Button variant="ghost" size="icon-sm" aria-label="Regenerate summary" loading={regen.isPending} onClick={() => regen.mutate(undefined)}>
              {!regen.isPending && <RefreshCw />}
            </Button>
          ) : null
        }
      >
        {summary.isFetching ? (
          <div className="space-y-2">
            <Skeleton className="h-3 w-full" />
            <Skeleton className="h-3 w-4/5" />
          </div>
        ) : summary.data ? (
          <p className="whitespace-pre-line rounded-lg bg-accent-soft/60 p-3 text-[13px] leading-relaxed text-fg">{summary.data.summary}</p>
        ) : (
          <Button variant="outline" size="sm" className="w-full" onClick={() => summary.refetch()}>
            <Sparkles className="text-accent" /> Summarise this conversation
          </Button>
        )}
        {summary.error ? (
          <p className="mt-2 text-xs text-danger">{isAiUnavailable(summary.error) ? AI_NOT_CONFIGURED : errorMessage(summary.error, "Couldn't summarise right now.")}</p>
        ) : null}
      </Section>
      )}

      <Section title="Internal notes">
        <form
          onSubmit={(e) => {
            e.preventDefault()
            if (note.trim()) addNote.mutate(note.trim())
          }}
          className="space-y-2"
        >
          <Textarea value={note} onChange={(e) => setNote(e.target.value)} placeholder="Only your team sees notes" className="min-h-[70px] text-[13px]" />
          <Button type="submit" size="sm" variant="secondary" loading={addNote.isPending} disabled={!note.trim()} className="w-full">
            <StickyNote /> Add note
          </Button>
        </form>
        <ul className="mt-3 space-y-2">
          {notes.data?.items.map((n) => (
            <li key={n.id} className="group rounded-lg border border-warning/30 bg-warning-soft/50 p-2.5 text-[13px]">
              <p className="whitespace-pre-wrap">{n.body}</p>
              <div className="mt-1.5 flex items-center justify-between text-[11px] text-muted">
                <span>
                  {n.author?.name ?? "Team"}, {timeAgo(n.created_at)}
                </span>
                <button aria-label="Delete note" className="opacity-0 transition-opacity group-hover:opacity-100" onClick={() => delNote.mutate(n.id)}>
                  <Trash2 className="size-3.5 hover:text-danger" />
                </button>
              </div>
            </li>
          ))}
        </ul>
      </Section>

      <Section title="Conversation">
        <dl className="grid grid-cols-2 gap-y-2 text-[13px]">
          <dt className="text-muted">Started</dt>
          <dd className="text-right">{formatDate(conversation.created_at)}</dd>
          <dt className="text-muted">Last customer message</dt>
          <dd className="text-right">{conversation.last_inbound_at ? timeAgo(conversation.last_inbound_at) : "—"}</dd>
          <dt className="text-muted">Reply window</dt>
          <dd className="text-right">{conversation.window_state === "open" || (!conversation.is_expired && conversation.window_state !== "expired") ? "Open" : "Closed"}</dd>
        </dl>
      </Section>
    </div>
  )
}
