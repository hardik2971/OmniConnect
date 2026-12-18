"use client"

import { useState } from "react"
import Link from "next/link"
import { useQuery } from "@tanstack/react-query"
import { Bot, FlaskConical, History, MoreHorizontal, Pencil, Plus, Trash2 } from "lucide-react"
import { aiChatbotsApi, type AiBotBody } from "@/api/ai-chatbots.api"
import { knowledgeBaseApi } from "@/api/knowledge-base.api"
import { productsApi } from "@/api/commerce.api"
import { Badge, type Tone } from "@/components/ui/badge"
import { Button } from "@/components/ui/button"
import { Dialog } from "@/components/ui/dialog"
import { Field, Input, Select, Textarea } from "@/components/ui/input"
import { Menu } from "@/components/ui/menu"
import { Switch } from "@/components/ui/switch"
import { AgentPlayground } from "@/components/ai/agent-playground"
import { AutomationsNav } from "@/components/automations/automations-nav"
import { confirm } from "@/components/shared/confirm"
import { DataTable } from "@/components/shared/data-table"
import { PageHeader } from "@/components/shared/page-header"
import { useAiStatus } from "@/hooks/use-ai-status"
import { useList } from "@/hooks/use-list"
import { useMutate } from "@/hooks/use-mutate"
import { cn, formatDate, formatNumber } from "@/lib/utils"
import { translate, useT } from "@/lib/i18n"
import type { AiBot, AiBotLog } from "@/types/ai"

const MAX_INSTRUCTIONS = 8000

const ROLES: { label: string; text: string }[] = [
  { label: "Customer support", text: "You handle support. Find out what went wrong, ask for the order number when it matters, and give clear steps. If the problem needs a person (refunds, damage, complaints), say that a teammate can help and ask the customer to write \"human\"." },
  { label: "Shop assistant", text: "You help people choose and buy. Ask what they need it for and their budget, then suggest at most three products with price and stock. Mention a suitable extra only once. Never pressure anyone." },
  { label: "Lead qualifier", text: "You welcome new leads. One question at a time, find out their name, company, what they need, the size of the job and when they want to start. Then summarise it and say that a teammate will get in touch." },
  { label: "Appointments", text: "You help people prepare for an appointment. Ask which service they want, the day and time that suits them, and anything the team should know. Share the booking link if it is in the overview. Never confirm a time yourself." },
  { label: "Questions and policies", text: "You answer questions about policies. Be exact and short, give time limits and conditions as they are written, and say so when something isn't covered instead of guessing." },
]

const count = (n: number, one: string, many: string) => translate(n === 1 ? one : many, { count: n })

/** Rules, chatbots and phone agents that pick this agent; the main agent also answers wherever none is picked. */
function UsedIn({ bot }: { bot: AiBot }) {
  const t = useT()
  const u = bot.used_in
  const places = [
    u?.rules ? count(u.rules, "{count} rule", "{count} rules") : "",
    u?.flows ? count(u.flows, "{count} chatbot", "{count} chatbots") : "",
    u?.voice_bots ? count(u.voice_bots, "{count} phone agent", "{count} phone agents") : "",
  ].filter(Boolean)
  if (!places.length) return <span className="text-muted">{bot.is_default ? t("Wherever no agent is chosen") : t("Not in use")}</span>
  return (
    <div className="flex flex-wrap gap-1">
      {places.map((p) => (
        <Badge key={p} tone="neutral">
          {p}
        </Badge>
      ))}
      {bot.is_default && <Badge tone="neutral">{t("Fallback")}</Badge>}
    </div>
  )
}

const tempLabel = (x: number) => (x <= 0.3 ? "Precise" : x <= 0.65 ? "Balanced" : "Creative")

const EMPTY: AiBotBody = { name: "", description: "", instructions: "", temperature: 0.3, knowledge_base_id: null, store_data_enabled: false, is_active: true, is_default: false }

function BotDialog({ bot, onClose }: { bot: AiBot | null; onClose: () => void }) {
  const t = useT()
  const [v, setV] = useState<AiBotBody>(
    bot
      ? { name: bot.name, description: bot.description ?? "", instructions: bot.instructions ?? "", temperature: bot.temperature, knowledge_base_id: bot.knowledge_base_id ?? null, store_data_enabled: bot.store_data_enabled, is_active: bot.is_active, is_default: bot.is_default }
      : EMPTY,
  )
  const set = (patch: Partial<AiBotBody>) => setV((x) => ({ ...x, ...patch }))
  const bases = useQuery({ queryKey: ["knowledge-bases", "list"], queryFn: () => knowledgeBaseApi.list({ per_page: 100 }) })
  const save = useMutate(
    () => {
      const body = { ...v, name: v.name.trim(), description: v.description?.trim() || null, instructions: v.instructions?.trim() || null }
      return bot ? aiChatbotsApi.update(bot.id, body) : aiChatbotsApi.create(body)
    },
    { success: bot ? "AI agent saved" : "AI agent created", invalidate: [["ai-chatbots"]], onSuccess: onClose },
  )
  const toggle = (label: string, hint: string, key: "store_data_enabled" | "is_active" | "is_default") => (
    <div className="flex items-start justify-between gap-4 py-3">
      <div>
        <p className="text-sm font-medium">{t(label)}</p>
        <p className="text-[13px] text-muted">{t(hint)}</p>
      </div>
      <Switch label={t(label)} checked={v[key]} onCheckedChange={(on) => set({ [key]: on })} />
    </div>
  )
  return (
    <Dialog
      open
      onClose={onClose}
      size="lg"
      title={bot ? "Edit AI agent" : "New AI agent"}
      footer={
        <>
          <Button variant="ghost" onClick={onClose}>
            Cancel
          </Button>
          <Button loading={save.isPending} disabled={!v.name.trim()} onClick={() => save.mutate(undefined)}>
            {bot ? "Save" : "Create agent"}
          </Button>
        </>
      }
    >
      <div className="space-y-4">
        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
          <Field label="Name" required htmlFor="bot-name">
            <Input id="bot-name" value={v.name} maxLength={255} onChange={(e) => set({ name: e.target.value })} placeholder="Shop assistant" />
          </Field>
          <Field label="Knowledge base" htmlFor="bot-kb">
            <Select id="bot-kb" value={v.knowledge_base_id ?? ""} onChange={(e) => set({ knowledge_base_id: e.target.value || null })}>
              <option value="">All knowledge bases</option>
              {bases.data?.items.map((k) => (
                <option key={k.id} value={k.id}>
                  {k.name}
                </option>
              ))}
            </Select>
          </Field>
        </div>
        <Field label="Description" htmlFor="bot-desc" hint="Only your team sees this.">
          <Input id="bot-desc" value={v.description ?? ""} maxLength={1000} onChange={(e) => set({ description: e.target.value })} />
        </Field>
        <Field label="Instructions" htmlFor="bot-inst" hint={t("How the agent should behave and what it should ask. {used} of {max} characters.", { used: formatNumber(v.instructions?.length ?? 0), max: formatNumber(MAX_INSTRUCTIONS) })}>
          <div className="space-y-2">
            <div className="flex flex-wrap gap-1.5">
              {ROLES.map((r) => (
                <button
                  key={r.label}
                  type="button"
                  className="rounded-full border border-border px-3 py-1 text-[13px] text-muted hover:border-primary/40 hover:text-fg"
                  onClick={async () => {
                    const own = v.instructions?.trim()
                    if (own && !ROLES.some((x) => x.text === own) && !(await confirm({ title: "Replace your instructions?", description: t("The “{role}” text takes their place.", { role: t(r.label) }), confirmLabel: "Replace" }))) return
                    set({ instructions: r.text })
                  }}
                >
                  {t(r.label)}
                </button>
              ))}
            </div>
            <Textarea id="bot-inst" className="min-h-40" maxLength={MAX_INSTRUCTIONS} value={v.instructions ?? ""} onChange={(e) => set({ instructions: e.target.value })} placeholder="You are Maya, the assistant of our shop. Be friendly and brief." />
          </div>
        </Field>
        <Field label={t("Wording: {level}", { level: t(tempLabel(v.temperature)) })} htmlFor="bot-temp" hint="Precise keeps to the same wording. Creative varies it more. Some AI models ignore this.">
          <input id="bot-temp" type="range" min={0} max={1} step={0.05} value={v.temperature} onChange={(e) => set({ temperature: Number(e.target.value) })} className="w-full accent-[var(--primary)]" />
        </Field>
        <div className="divide-y divide-border border-t border-border">
          {toggle("Use live shop data", "The agent sees matching products with price and stock, and the orders of the customer it is talking to.", "store_data_enabled")}
          {toggle("Main agent", "Answers wherever no other agent is chosen.", "is_default")}
          {toggle("Active", "Off, it stops answering and its chats go to your team.", "is_active")}
        </div>
      </div>
    </Dialog>
  )
}

const LOG_STATUS: Record<AiBotLog["status"], { label: string; tone: Tone }> = {
  replied: { label: "Replied", tone: "success" },
  handed_off: { label: "Passed to your team", tone: "info" },
  limit_reached: { label: "Plan limit reached", tone: "warning" },
  no_knowledge: { label: "Nothing to answer from", tone: "warning" },
  failed: { label: "Failed", tone: "danger" },
}

function LogsDialog({ bot, onClose }: { bot: AiBot; onClose: () => void }) {
  const t = useT()
  const [status, setStatus] = useState("")
  const [open, setOpen] = useState<string | null>(null)
  const list = useList<AiBotLog>(["ai-chatbots", bot.id, "logs"], (p) => aiChatbotsApi.logs(bot.id, p), { perPage: 10, filters: { status: status || undefined } })
  return (
    <Dialog open onClose={onClose} size="xl" title={t("History: {name}", { name: bot.name })} description="What customers asked and how the agent answered. Kept for 90 days.">
      <DataTable<AiBotLog>
        rows={list.items}
        rowKey={(r) => r.id}
        loading={list.isLoading}
        fetching={list.isFetching}
        error={list.error}
        onRetry={() => list.refetch()}
        pagination={list.pagination}
        onPageChange={list.setPage}
        search={list.search}
        onSearch={list.setSearch}
        searchPlaceholder="Search questions and answers"
        onRowClick={(r) => setOpen(open === r.id ? null : r.id)}
        toolbar={
          <Select aria-label={t("Result")} value={status} onChange={(e) => setStatus(e.target.value)} className="h-9 w-52">
            <option value="">Any result</option>
            {Object.entries(LOG_STATUS).map(([k, s]) => (
              <option key={k} value={k}>
                {s.label}
              </option>
            ))}
          </Select>
        }
        empty={{ title: status || list.search ? "Nothing matches" : "No history yet", description: "Entries appear here once the agent answers a customer." }}
        columns={[
          {
            key: "q",
            header: "Question and answer",
            cell: (r) => (
              <div className="max-w-xl">
                <p className={cn("font-medium", open !== r.id && "line-clamp-1")}>{r.question || "—"}</p>
                <p className={cn("text-[13px] text-muted", open === r.id ? "whitespace-pre-wrap" : "line-clamp-1")}>{r.answer || r.error}</p>
                {open === r.id && (
                  <p className="mt-1.5 text-xs text-muted">
                    {[r.sources.length ? t("Closest knowledge: {sources}", { sources: r.sources.join(", ") }) : "", r.model, r.duration_ms ? `${(r.duration_ms / 1000).toFixed(1)} s` : "", r.input_tokens ? t("{count} tokens", { count: formatNumber(r.input_tokens + (r.output_tokens ?? 0)) }) : ""].filter(Boolean).join(" · ")}
                  </p>
                )}
              </div>
            ),
          },
          { key: "s", header: "Result", cell: (r) => <Badge tone={LOG_STATUS[r.status]?.tone}>{LOG_STATUS[r.status] ? t(LOG_STATUS[r.status].label) : r.status}</Badge> },
          {
            key: "c",
            header: "Contact",
            hideOnMobile: true,
            cell: (r) =>
              r.conversation_id ? (
                <Link href={`/inbox?c=${r.conversation_id}`} className="hover:underline" onClick={(e) => e.stopPropagation()}>
                  {r.contact_name ?? t("Open chat")}
                </Link>
              ) : (
                "—"
              ),
          },
          { key: "t", header: "Time", hideOnMobile: true, cell: (r) => <span className="text-muted">{formatDate(r.created_at, true)}</span> },
        ]}
      />
    </Dialog>
  )
}

function TestDialog({ bot, onClose }: { bot: AiBot; onClose: () => void }) {
  const t = useT()
  // Questions that fit this shop and this knowledge base.
  const entries = useQuery({
    queryKey: ["ai-chatbots", bot.id, "suggestions"],
    queryFn: async () => {
      const out: string[] = []
      const kb = bot.knowledge_base_id ?? (await knowledgeBaseApi.list({ per_page: 1 })).items[0]?.id
      if (kb) out.push(...(await knowledgeBaseApi.entries(kb, { per_page: 3 })).items.map((e) => e.question ?? "").filter(Boolean))
      if (bot.store_data_enabled) out.push(...(await productsApi.list({ per_page: 2 })).items.map((p) => translate("Is {name} in stock?", { name: p.name })))
      return out
    },
    retry: false,
  })
  return (
    <Dialog open onClose={onClose} size="lg" title={t("Try {name}", { name: bot.name })} description="Ask what a customer might. Nothing is sent, and it doesn't count towards your plan.">
      <AgentPlayground botId={bot.id} suggestions={entries.data} />
    </Dialog>
  )
}

export function AiBotsView() {
  const t = useT()
  const [active, setActive] = useState("")
  const list = useList<AiBot>(["ai-chatbots", "list"], (p) => aiChatbotsApi.list(p), { filters: { is_active: active || undefined } })
  const [dialog, setDialog] = useState<{ kind: "edit" | "logs" | "test"; bot: AiBot | null } | null>(null)
  const ai = useAiStatus()
  const inv = [["ai-chatbots"]]
  const toggle = useMutate((b: AiBot) => aiChatbotsApi.update(b.id, { is_active: !b.is_active }), { success: (b) => (b.is_active ? "The agent is on" : "The agent is off"), invalidate: inv })
  const remove = useMutate((id: string) => aiChatbotsApi.remove(id), { success: "AI agent deleted", invalidate: inv })
  const create = (
    <Button size="sm" onClick={() => setDialog({ kind: "edit", bot: null })}>
      <Plus /> New AI agent
    </Button>
  )
  return (
    <>
      <PageHeader title="AI agents" description="Assistants that answer customers from your knowledge, each with its own role.">
        <AutomationsNav />
      </PageHeader>
      {ai.ready && !ai.configured && <p className="mb-4 rounded-xl bg-warning-soft px-4 py-3 text-sm text-warning">{t("AI isn't set up on this server yet. You can prepare agents now; they start answering once an administrator connects an AI provider.")}</p>}
      <DataTable<AiBot>
        rows={list.items}
        rowKey={(r) => r.id}
        loading={list.isLoading}
        fetching={list.isFetching}
        error={list.error}
        onRetry={() => list.refetch()}
        pagination={list.pagination}
        onPageChange={list.setPage}
        search={list.search}
        onSearch={list.setSearch}
        searchPlaceholder="Search AI agents"
        onRowClick={(bot) => setDialog({ kind: "edit", bot })}
        toolbar={
          <>
            <Select aria-label={t("Status")} value={active} onChange={(e) => setActive(e.target.value)} className="h-9 w-36">
              <option value="">Any status</option>
              <option value="1">Active</option>
              <option value="0">Off</option>
            </Select>
            {create}
          </>
        }
        empty={{ icon: <Bot />, title: list.search || active ? "No AI agent matches" : "No AI agents yet", description: "Create one for support, another for sales. Choose which one answers in a rule, a chatbot step or a chat.", action: create }}
        columns={[
          {
            key: "name",
            header: "Agent",
            cell: (b) => (
              <div className="min-w-0">
                <p className="flex flex-wrap items-center gap-2 font-medium">
                  {b.name} {b.is_default && <Badge tone="primary">{t("Main agent")}</Badge>}
                </p>
                {b.description && <p className="line-clamp-1 max-w-md text-[13px] text-muted">{b.description}</p>}
              </div>
            ),
          },
          { key: "kb", header: "Knowledge", hideOnMobile: true, cell: (b) => <span className="text-muted">{[b.knowledge_base_name ?? t("All knowledge bases"), b.store_data_enabled ? t("shop data") : ""].filter(Boolean).join(", ")}</span> },
          { key: "used", header: "Used in", hideOnMobile: true, cell: (b) => <UsedIn bot={b} /> },
          { key: "replies", header: "Replies", hideOnMobile: true, cell: (b) => <span className="tabular-nums">{formatNumber(b.replies_count)}</span> },
          { key: "last", header: "Last active", hideOnMobile: true, cell: (b) => <span className="text-muted">{b.last_used_at ? formatDate(b.last_used_at, true) : t("Never")}</span> },
          {
            key: "on",
            header: "Active",
            className: "w-20",
            cell: (b) => (
              <span onClick={(e) => e.stopPropagation()}>
                <Switch label={t("{name} is active", { name: b.name })} checked={b.is_active} onCheckedChange={() => toggle.mutate(b)} />
              </span>
            ),
          },
          {
            key: "actions",
            header: <span className="sr-only">{t("Actions")}</span>,
            className: "w-12 text-right",
            cell: (b) => (
              <div onClick={(e) => e.stopPropagation()}>
                <Menu
                  portal
                  trigger={(p) => (
                    <Button variant="ghost" size="icon-sm" aria-label={t("Actions for {name}", { name: b.name })} {...p}>
                      <MoreHorizontal />
                    </Button>
                  )}
                  items={[
                    { label: "Try it", icon: <FlaskConical />, onSelect: () => setDialog({ kind: "test", bot: b }) },
                    { label: "History", icon: <History />, onSelect: () => setDialog({ kind: "logs", bot: b }) },
                    { label: "Edit", icon: <Pencil />, onSelect: () => setDialog({ kind: "edit", bot: b }) },
                    {
                      label: "Delete",
                      icon: <Trash2 />,
                      danger: true,
                      onSelect: async () => {
                        const use = await aiChatbotsApi.usage(b.id).catch(() => null)
                        const places = [...(use?.rules ?? []), ...(use?.flows ?? [])].map((x) => `“${x.name}”`)
                        const description = [
                          places.length ? t("{names} will use your main agent instead.", { names: places.join(", ") }) : "",
                          use?.open_chats ? (use.open_chats === 1 ? t("1 open chat goes back to your team.") : t("{count} open chats go back to your team.", { count: formatNumber(use.open_chats) })) : "",
                          t("Its history is deleted too."),
                        ].filter(Boolean).join(" ")
                        if (await confirm({ title: t("Delete “{name}”?", { name: b.name }), description, danger: true, confirmLabel: "Delete" })) remove.mutate(b.id)
                      },
                    },
                  ]}
                />
              </div>
            ),
          },
        ]}
      />
      {dialog?.kind === "edit" && <BotDialog bot={dialog.bot} onClose={() => setDialog(null)} />}
      {dialog?.kind === "logs" && dialog.bot && <LogsDialog bot={dialog.bot} onClose={() => setDialog(null)} />}
      {dialog?.kind === "test" && dialog.bot && <TestDialog bot={dialog.bot} onClose={() => setDialog(null)} />}
    </>
  )
}
