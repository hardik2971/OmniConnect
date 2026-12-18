"use client"

import { useState } from "react"
import Link from "next/link"
import { useQuery, useQueryClient } from "@tanstack/react-query"
import { BellOff, BellRing, Check, RefreshCw, Sparkles, StickyNote, Trash2, UserRound } from "lucide-react"
import { conversationNotesApi, conversationsApi, conversationTagsApi } from "@/api/inbox.api"
import { contactsApi, type ContactBody } from "@/api/contacts.api"
import { dealsApi } from "@/api/crm.api"
import { usersApi, teamsApi } from "@/api/settings.api"
import { Avatar } from "@/components/ui/avatar"
import { Button } from "@/components/ui/button"
import { Input, Select, Textarea } from "@/components/ui/input"
import { Skeleton } from "@/components/ui/skeleton"
import { Switch } from "@/components/ui/switch"
import { TintDot } from "@/components/crm/crm-shared"
import { StatusBadge } from "@/components/ui/badge"
import { AiBotSelect } from "@/components/ai/ai-bot-select"
import { ChipInput } from "@/components/shared/chip-input"
import { useMutate } from "@/hooks/use-mutate"
import { AI_NOT_CONFIGURED, isAiUnavailable } from "@/hooks/use-ai-status"
import { useAiEnabled } from "@/hooks/use-ai-enabled"
import { CHANNELS, channelOf } from "@/lib/channels"
import { errorMessage } from "@/lib/http"
import { contactName, contactPhone } from "@/components/inbox/inbox-utils"
import { saveContact } from "@/components/contacts/number-change"
import { formatCurrency, formatDate, humanize, timeAgo } from "@/lib/utils"
import { useAuthStore } from "@/store/auth-store"
import { useT } from "@/lib/i18n"
import { LIFECYCLE } from "@/components/contacts/lifecycle"
import type { Contact, Conversation, LifecycleStage } from "@/types/models"

function Section({ title, children, action }: { title: string; children: React.ReactNode; action?: React.ReactNode }) {
  const t = useT()
  return (
    <section className="border-b border-border px-4 py-4">
      <div className="mb-2.5 flex items-center justify-between">
        <h3 className="font-sans text-[13px] font-semibold text-fg">{t(title)}</h3>
        {action}
      </div>
      {children}
    </section>
  )
}

/** This contact's open deals, with their stage and value. */
function ContactDeals({ contactId }: { contactId: string }) {
  const deals = useQuery({ queryKey: ["deals", "contact", contactId, "open"], queryFn: () => dealsApi.list({ contact_id: contactId, status: "open", per_page: 5 }) })
  const currency = useAuthStore((s) => s.business?.crm_currency) ?? "INR"
  if (!deals.data?.items.length) return null
  return (
    <Section title="Open deals">
      <ul className="space-y-1.5">
        {deals.data.items.map((d) => (
          <li key={d.id} className="flex items-center gap-2 rounded-lg bg-surface-2/60 px-2.5 py-2 text-[13px]">
            <TintDot color={d.stage_color} />
            <span className="min-w-0 flex-1">
              <span className="block truncate font-medium">{d.title}</span>
              <span className="block truncate text-xs text-muted">{d.stage_name}</span>
            </span>
            <span className="tabular-nums">{formatCurrency(d.value, currency)}</span>
          </li>
        ))}
      </ul>
    </Section>
  )
}

const STORE: Record<string, string> = { shopify: "Shopify", woocommerce: "WooCommerce" }

/** This customer's latest orders from every store, and carts they left open. */
function ContactOrders({ contactId }: { contactId: string }) {
  const q = useQuery({ queryKey: ["contacts", contactId, "commerce"], queryFn: () => contactsApi.commerce(contactId) })
  const t = useT()
  const { orders = [], carts = [] } = q.data ?? {}
  if (!orders.length && !carts.length) return null
  const cash = (total: string | null, currency: string | null) => formatCurrency(Number(total ?? 0), currency ?? "INR")
  return (
    <Section title="Orders">
      <ul className="space-y-1.5">
        {carts.map((c) => (
          <li key={c.id} className="flex items-center gap-2 rounded-lg bg-warning-soft px-2.5 py-2 text-[13px]">
            <span className="min-w-0 flex-1">
              <span className="block font-medium text-warning">{t("Open cart")}</span>
              <span className="block truncate text-xs text-muted">
                {t(c.items === 1 ? "{n} item" : "{n} items", { n: c.items })}, {timeAgo(c.date)}
                {c.recovery_url && (
                  <>
                    {", "}
                    <a href={c.recovery_url} target="_blank" rel="noreferrer" className="text-primary hover:underline">
                      {t("open")}
                    </a>
                  </>
                )}
              </span>
            </span>
            <span className="tabular-nums">{cash(c.total, c.currency)}</span>
          </li>
        ))}
        {orders.map((o) => (
          <li key={o.id} className="flex items-center gap-2 rounded-lg bg-surface-2/60 px-2.5 py-2 text-[13px]">
            <span className="min-w-0 flex-1">
              <span className="block truncate font-medium">{o.number}</span>
              <span className="block truncate text-xs text-muted">{[humanize(o.status ?? ""), o.payment_status && humanize(o.payment_status), STORE[o.source], o.date && formatDate(o.date)].filter(Boolean).join(" · ")}</span>
            </span>
            <span className="tabular-nums">{cash(o.total, o.currency)}</span>
          </li>
        ))}
      </ul>
    </Section>
  )
}

/** Edit the contact's name, email, number and stage, and mute their alerts, without leaving the chat. */
function ContactEditor({ contactId, conversationId }: { contactId: string; conversationId: string }) {
  const q = useQuery({ queryKey: ["contact", contactId], queryFn: () => contactsApi.get(contactId) })
  const t = useT()
  const invalidate = [["contacts"], ["contact", contactId], ["conversations"], ["conversation", conversationId]]
  const save = useMutate((body: Partial<ContactBody>) => saveContact(contactId, body), { success: "Contact saved", invalidate })
  const mute = useMutate((is_muted: boolean) => contactsApi.update(contactId, { is_muted }), {
    success: (c) => (c.is_muted ? "Alerts for this contact are off" : "Alerts for this contact are on"),
    invalidate,
  })
  const c = q.data
  return (
    <Section
      title="Contact details"
      action={
        c && (
          <Button
            variant="ghost"
            size="sm"
            loading={mute.isPending}
            title={t(c.is_muted ? "Alerts for this contact are off" : "Stop alerts for this contact's messages")}
            onClick={() => mute.mutate(!c.is_muted)}
          >
            {!mute.isPending && (c.is_muted ? <BellRing /> : <BellOff />)} {c.is_muted ? "Unmute" : "Mute"}
          </Button>
        )
      }
    >
      {c ? (
        // Re-mounts with fresh values after every save or outside change.
        <ContactForm key={`${c.id}:${c.updated_at ?? ""}`} contact={c} saving={save.isPending} onSave={(b) => save.mutate(b)} />
      ) : (
        <div className="space-y-2">
          <Skeleton className="h-9 w-full" />
          <Skeleton className="h-9 w-full" />
        </div>
      )}
    </Section>
  )
}

function ContactForm({ contact, saving, onSave }: { contact: Contact; saving: boolean; onSave: (b: Partial<ContactBody>) => void }) {
  const [name, setName] = useState(contact.name ?? "")
  const [email, setEmail] = useState(contact.email ?? "")
  const [stage, setStage] = useState<LifecycleStage | "">(contact.lifecycle_stage ?? "")
  const [countryCode, setCountryCode] = useState(contact.country_code ?? "")
  const [number, setNumber] = useState(contact.contact_no ?? "")
  const t = useT()
  // Members who only see masked numbers can't change them (the API refuses too).
  const masked = (contact.contact_no ?? "").includes("*")
  const digits = (v: string) => v.replace(/\D/g, "")
  const changes: Partial<ContactBody> = {}
  if (name.trim() && name.trim() !== contact.name) changes.name = name.trim()
  if (!masked && digits(number) && (digits(number) !== digits(contact.contact_no ?? "") || digits(countryCode) !== digits(contact.country_code ?? ""))) {
    changes.country_code = digits(countryCode)
    changes.contact_no = digits(number)
  }
  if (email.trim() !== (contact.email ?? "")) changes.email = email.trim() || null
  if (stage && stage !== contact.lifecycle_stage) changes.lifecycle_stage = stage
  const dirty = Object.keys(changes).length > 0
  return (
    <form
      onSubmit={(e) => {
        e.preventDefault()
        if (dirty) onSave(changes)
      }}
      className="space-y-2"
    >
      <Input value={name} onChange={(e) => setName(e.target.value)} placeholder="Name" aria-label="Contact name" maxLength={255} className="h-9 text-[13px]" />
      <Input type="email" value={email} onChange={(e) => setEmail(e.target.value)} placeholder="Email" aria-label="Contact email" maxLength={255} className="h-9 text-[13px]" />
      <div className="flex gap-2">
        <Input
          value={countryCode}
          onChange={(e) => setCountryCode(e.target.value)}
          placeholder="91"
          aria-label={t("Country code")}
          inputMode="numeric"
          maxLength={6}
          disabled={masked}
          className="h-9 w-16 text-[13px]"
        />
        <Input
          type="tel"
          value={number}
          onChange={(e) => setNumber(e.target.value)}
          placeholder={t("Phone number")}
          aria-label={t("Phone number")}
          maxLength={32}
          disabled={masked}
          title={masked ? t("Numbers are hidden for your role") : undefined}
          className="h-9 min-w-0 flex-1 text-[13px]"
        />
      </div>
      <Select aria-label={t("Lifecycle stage")} value={stage} onChange={(e) => setStage(e.target.value as LifecycleStage | "")} className="h-9">
        {/* The API can't clear a stage once set, so "Not set" is only shown while empty. */}
        {!contact.lifecycle_stage && <option value="">No lifecycle stage</option>}
        {Object.entries(LIFECYCLE).map(([v, s]) => (
          <option key={v} value={v}>
            {s.label}
          </option>
        ))}
      </Select>
      <Button type="submit" size="sm" variant="secondary" loading={saving} disabled={!dirty} className="w-full">
        <Check /> Save contact
      </Button>
    </form>
  )
}

export function DetailsPanel({ conversation }: { conversation: Conversation }) {
  const id = conversation.id
  const channel = channelOf(conversation)
  const [note, setNote] = useState("")
  const users = useQuery({ queryKey: ["users", "names"], queryFn: usersApi.names })
  const teams = useQuery({ queryKey: ["teams", "names"], queryFn: teamsApi.names })
  const tagOptions = useQuery({ queryKey: ["conversation-tags", "all"], queryFn: () => conversationTagsApi.list({ per_page: 100 }) })
  const notes = useQuery({ queryKey: ["notes", id], queryFn: () => conversationNotesApi.forConversation(id) })
  const qc = useQueryClient()
  const t = useT()
  // Hidden when no AI provider is configured on the server (from /auth/me features).
  const aiEnabled = useAiEnabled()
  const summary = useQuery({ queryKey: ["ai-summary", id], queryFn: () => conversationsApi.aiSummary(id), enabled: false, retry: false })

  const inv = [["conversations"], ["inbox-summary"]]
  const assign = useMutate((b: { assignee_id: string | null; team_id?: string | null }) => conversationsApi.assign(id, b), {
    success: "Assignment updated",
    invalidate: inv,
  })
  const setAi = useMutate((b: { ai_agent_active: boolean; ai_chatbot_id?: string | null }) => conversationsApi.update(id, b), {
    success: (c) => (c.ai_agent_active ? "The AI agent is answering" : "AI replies are off"),
    invalidate: [...inv, ["conversation", id]],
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
          <p className="text-sm text-muted">{contactPhone(conversation) || conversation.contact?.email}</p>
        </div>
        <div className="flex gap-1.5">
          <StatusBadge status={conversation.status} />
          {conversation.contact?.source && <span className="rounded-full bg-surface-2 px-2 py-0.5 text-xs text-muted">{conversation.contact.source}</span>}
        </div>
        {conversation.contact_id && (
          <Link href={`/contacts/details?id=${conversation.contact_id}`} className="text-xs font-medium text-primary hover:underline">
            <UserRound className="mr-1 inline size-3" /> {t("Open contact")}
          </Link>
        )}
      </div>

      {conversation.contact_id && <ContactEditor contactId={conversation.contact_id} conversationId={id} />}

      <Section title="Assignment">
        <div className="space-y-2">
          <Select
            aria-label={t("Assign to agent")}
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
            aria-label={t("Assign to team")}
            value={conversation.team_id ?? ""}
            onChange={(e) => assign.mutate({ assignee_id: conversation.assignee_id, team_id: e.target.value || null })}
            className="h-9"
          >
            <option value="">No team</option>
            {teams.data?.map((tm) => (
              <option key={tm.id} value={tm.id}>
                {tm.name}
              </option>
            ))}
          </Select>
        </div>
      </Section>

      {aiEnabled && (
        <Section
          title="AI replies"
          action={<Switch label={t("AI replies")} checked={!!conversation.ai_agent_active} disabled={setAi.isPending} onCheckedChange={(v) => setAi.mutate({ ai_agent_active: v })} />}
        >
          {conversation.ai_agent_active && (
            <AiBotSelect className="mb-2 h-9" value={conversation.ai_chatbot_id} disabled={setAi.isPending} onChange={(botId) => setAi.mutate({ ai_agent_active: true, ai_chatbot_id: botId })} />
          )}
          <p className="text-[13px] text-muted">
            {t(conversation.ai_agent_active ? "The AI agent answers this customer. It stops when someone on your team replies." : "Let the AI agent answer new messages in this chat.")}
          </p>
        </Section>
      )}

      {conversation.contact_id && <ContactDeals contactId={conversation.contact_id} />}
      {conversation.contact_id && <ContactOrders contactId={conversation.contact_id} />}

      <Section title="Tags">
        <ChipInput
          value={conversation.tags ?? []}
          onChange={(tags) => setTags.mutate(tags)}
          placeholder={t("Add a tag")}
          suggestions={tagOptions.data?.items.map((tg) => tg.name)}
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
          <p className="mt-2 text-xs text-danger">{t(isAiUnavailable(summary.error) ? AI_NOT_CONFIGURED : errorMessage(summary.error, "Couldn't summarise right now."))}</p>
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
                  {n.author?.name ?? t("Team")}, {timeAgo(n.created_at)}
                </span>
                <button aria-label={t("Delete note")} className="opacity-0 transition-opacity group-hover:opacity-100" onClick={() => delNote.mutate(n.id)}>
                  <Trash2 className="size-3.5 hover:text-danger" />
                </button>
              </div>
            </li>
          ))}
        </ul>
      </Section>

      <Section title="Conversation">
        <dl className="grid grid-cols-2 gap-y-2 text-[13px]">
          <dt className="text-muted">{t("Started")}</dt>
          <dd className="text-right">{formatDate(conversation.created_at)}</dd>
          <dt className="text-muted">{t("Last customer message")}</dt>
          <dd className="text-right">{conversation.last_inbound_at ? timeAgo(conversation.last_inbound_at) : "—"}</dd>
          <dt className="text-muted">{t("Channel")}</dt>
          <dd className="text-right">{CHANNELS[channel].label}</dd>
          {channel === "webchat" ? (
            <>
              <dt className="text-muted">{t("Last on your site")}</dt>
              <dd className="text-right">{conversation.web_visitor?.last_seen_at ? timeAgo(conversation.web_visitor.last_seen_at) : "—"}</dd>
              {conversation.web_visitor?.page_url && (
                <>
                  <dt className="text-muted">{t("Page")}</dt>
                  <dd className="min-w-0 text-right">
                    <a href={conversation.web_visitor.page_url} target="_blank" rel="noreferrer" className="block truncate text-primary hover:underline" title={conversation.web_visitor.page_url}>
                      {conversation.web_visitor.page_url.replace(/^https?:\/\//, "")}
                    </a>
                  </dd>
                </>
              )}
            </>
          ) : (
            <>
              <dt className="text-muted">{t("Reply window")}</dt>
              <dd className="text-right">{conversation.window_state === "open" || (!conversation.is_expired && conversation.window_state !== "expired") ? t("Open") : t("Closed")}</dd>
            </>
          )}
        </dl>
      </Section>
    </div>
  )
}
