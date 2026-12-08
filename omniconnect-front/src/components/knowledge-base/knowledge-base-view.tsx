"use client"

import { useState } from "react"
import { useQuery, useQueryClient } from "@tanstack/react-query"
import { AnimatePresence, motion } from "framer-motion"
import { BookOpen, Bot, MoreHorizontal, Pencil, Plus, Send, Sparkles, Trash2, X } from "lucide-react"
import { toast } from "sonner"
import { Button } from "@/components/ui/button"
import { Card, CardBody, CardHeader } from "@/components/ui/card"
import { Input, Textarea } from "@/components/ui/input"
import { Menu } from "@/components/ui/menu"
import { Skeleton } from "@/components/ui/skeleton"
import { Tabs } from "@/components/ui/tabs"
import { DataTable } from "@/components/shared/data-table"
import { PageHeader } from "@/components/shared/page-header"
import { ResourceFormDialog } from "@/components/shared/resource-form"
import { EmptyState, ErrorState } from "@/components/shared/states"
import { confirm } from "@/components/shared/confirm"
import { knowledgeBaseApi } from "@/api/knowledge-base.api"
import { aiApi } from "@/api/automations.api"
import { useList } from "@/hooks/use-list"
import { useMutate } from "@/hooks/use-mutate"
import { errorMessage } from "@/lib/http"
import { cn, formatDate, formatNumber } from "@/lib/utils"
import type { KnowledgeBase, KnowledgeEntry } from "@/types/models"

const kbFields = [
  { name: "name", label: "Name", required: true },
  { name: "description", label: "Description", type: "textarea" as const },
]
const entryFieldsFor = (cats: { id: string; name: string }[]) => [
  { name: "question", label: "Question", required: true, placeholder: "How long does delivery take?" },
  { name: "answer", label: "Answer", type: "textarea" as const, required: true },
  { name: "category_id", label: "Category", type: "select" as const, options: cats.map((c) => ({ value: c.id, label: c.name })), placeholder: "No category" },
]

function Entries({ kb }: { kb: KnowledgeBase }) {
  const qc = useQueryClient()
  const detail = useQuery({ queryKey: ["knowledge-bases", kb.id], queryFn: () => knowledgeBaseApi.get(kb.id) })
  const cats = detail.data?.categories ?? kb.categories ?? []
  const [category, setCategory] = useState<string>("")
  const [newCat, setNewCat] = useState("")
  const [editing, setEditing] = useState<KnowledgeEntry | null>(null)
  const [creating, setCreating] = useState(false)
  const list = useList<KnowledgeEntry>(["knowledge-bases", kb.id, "entries"], (p) => knowledgeBaseApi.entries(kb.id, p), {
    filters: { category_id: category || undefined },
  })
  const inv = [["knowledge-bases"]]
  const addCat = useMutate((name: string) => knowledgeBaseApi.addCategory(kb.id, { name }), { success: "Category added", invalidate: inv, onSuccess: () => setNewCat("") })
  const delCat = useMutate((id: string) => knowledgeBaseApi.removeCategory(id), { success: "Category removed", invalidate: inv })
  const delEntry = useMutate((id: string) => knowledgeBaseApi.removeEntry(id), { success: "Entry deleted", invalidate: inv })
  const fields = entryFieldsFor(cats)

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-center gap-2">
        <button
          onClick={() => setCategory("")}
          className={cn("rounded-full border px-3 py-1 text-[13px]", !category ? "border-primary bg-primary-soft text-primary-strong" : "border-border text-muted")}
        >
          All entries
        </button>
        <AnimatePresence initial={false}>
          {cats.map((c) => (
            <motion.span
              key={c.id}
              layout
              initial={{ opacity: 0, scale: 0.8 }}
              animate={{ opacity: 1, scale: 1 }}
              exit={{ opacity: 0, scale: 0.8 }}
              className={cn(
                "inline-flex items-center gap-1 rounded-full border py-1 pl-3 pr-1.5 text-[13px]",
                category === c.id ? "border-primary bg-primary-soft text-primary-strong" : "border-border text-muted",
              )}
            >
              <button onClick={() => setCategory(c.id)}>{c.name}</button>
              <button
                aria-label={`Remove category ${c.name}`}
                className="rounded-full p-0.5 hover:bg-danger-soft hover:text-danger"
                onClick={async () => {
                  if (await confirm({ title: `Remove the “${c.name}” category?`, description: "Entries in it stay, without a category.", danger: true, confirmLabel: "Remove" })) {
                    if (category === c.id) setCategory("")
                    delCat.mutate(c.id)
                  }
                }}
              >
                <X className="size-3" />
              </button>
            </motion.span>
          ))}
        </AnimatePresence>
        <form
          className="flex items-center gap-1"
          onSubmit={(e) => {
            e.preventDefault()
            if (newCat.trim()) addCat.mutate(newCat.trim())
          }}
        >
          <Input value={newCat} onChange={(e) => setNewCat(e.target.value)} placeholder="New category" className="h-8 w-36 text-[13px]" aria-label="New category name" />
          <Button type="submit" size="icon-sm" variant="outline" aria-label="Add category" loading={addCat.isPending}>
            <Plus />
          </Button>
        </form>
      </div>
      <DataTable<KnowledgeEntry>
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
        onRowClick={setEditing}
        toolbar={
          <Button size="sm" onClick={() => setCreating(true)}>
            <Plus /> New entry
          </Button>
        }
        empty={{
          title: "No entries yet",
          description: "Add questions and answers your AI agent and team can rely on.",
          action: (
            <Button size="sm" onClick={() => setCreating(true)}>
              <Plus /> New entry
            </Button>
          ),
        }}
        columns={[
          { key: "q", header: "Question", cell: (e) => <span className="font-medium">{e.question ?? e.title}</span> },
          { key: "a", header: "Answer", cell: (e) => <p className="line-clamp-2 max-w-lg text-muted">{e.answer ?? e.content}</p> },
          {
            key: "cat",
            header: "Category",
            hideOnMobile: true,
            cell: (e) => <span className="text-muted">{cats.find((c) => c.id === e.category_id)?.name ?? "—"}</span>,
          },
          {
            key: "x",
            header: <span className="sr-only">Actions</span>,
            className: "w-12 text-right",
            cell: (e) => (
              <div onClick={(ev) => ev.stopPropagation()}>
                <Button
                  variant="ghost"
                  size="icon-sm"
                  aria-label="Delete entry"
                  onClick={async () => {
                    if (await confirm({ title: "Delete this entry?", danger: true, confirmLabel: "Delete" })) delEntry.mutate(e.id)
                  }}
                >
                  <Trash2 />
                </Button>
              </div>
            ),
          },
        ]}
      />
      <ResourceFormDialog
        open={creating}
        onClose={() => setCreating(false)}
        title="New entry"
        size="lg"
        fields={fields}
        initial={{ category_id: category }}
        submitLabel="Add entry"
        onSubmit={async (v) => {
          try {
            await knowledgeBaseApi.addEntry(kb.id, v as { question: string; answer: string; category_id?: string | null })
            qc.invalidateQueries({ queryKey: ["knowledge-bases"] })
            toast.success("Entry added")
          } catch (e) {
            toast.error(errorMessage(e))
            throw e
          }
        }}
      />
      <ResourceFormDialog
        open={!!editing}
        onClose={() => setEditing(null)}
        title="Edit entry"
        size="lg"
        fields={fields}
        initial={editing ? { question: editing.question ?? editing.title ?? "", answer: editing.answer ?? editing.content ?? "", category_id: editing.category_id ?? "" } : null}
        onSubmit={async (v) => {
          try {
            await knowledgeBaseApi.updateEntry(editing!.id, v as Partial<KnowledgeEntry>)
            qc.invalidateQueries({ queryKey: ["knowledge-bases"] })
            toast.success("Entry saved")
          } catch (e) {
            toast.error(errorMessage(e))
            throw e
          }
        }}
      />
    </div>
  )
}

function KnowledgeBases() {
  const qc = useQueryClient()
  const list = useQuery({ queryKey: ["knowledge-bases", "list"], queryFn: () => knowledgeBaseApi.list({ per_page: 100 }) })
  const [selectedId, setSelectedId] = useState<string | null>(null)
  const [dialog, setDialog] = useState<{ mode: "create" | "edit"; kb?: KnowledgeBase } | null>(null)
  const remove = useMutate((id: string) => knowledgeBaseApi.remove(id), { success: "Knowledge base deleted", invalidate: [["knowledge-bases"]] })
  const items = list.data?.items ?? []
  const selected = items.find((k) => k.id === selectedId) ?? items[0]

  if (list.isLoading) return <Skeleton className="h-96 rounded-[var(--radius-lg)]" />
  if (list.error) return <ErrorState error={list.error} onRetry={() => list.refetch()} />

  return (
    <>
      {items.length === 0 ? (
        <Card>
          <EmptyState
            icon={<BookOpen />}
            title="Create your first knowledge base"
            description="Collect answers about shipping, pricing or policies. Your AI agent uses them to reply accurately."
            action={
              <Button onClick={() => setDialog({ mode: "create" })}>
                <Plus /> New knowledge base
              </Button>
            }
          />
        </Card>
      ) : (
        <div className="grid gap-5 lg:grid-cols-[260px_minmax(0,1fr)]">
          <div className="space-y-2">
            <Button variant="outline" className="w-full" onClick={() => setDialog({ mode: "create" })}>
              <Plus /> New knowledge base
            </Button>
            {items.map((kb) => {
              const active = kb.id === selected?.id
              return (
                <div
                  key={kb.id}
                  className={cn(
                    "group relative flex items-center gap-2 rounded-xl border p-3 transition-colors",
                    active ? "border-primary bg-primary-soft/40" : "border-border bg-surface hover:border-primary/40",
                  )}
                >
                  <button className="min-w-0 flex-1 text-left" onClick={() => setSelectedId(kb.id)}>
                    <p className="truncate font-medium">{kb.name}</p>
                    <p className="text-xs text-muted">{formatNumber(kb.entries_count ?? 0)} entries, updated {formatDate(kb.created_at)}</p>
                  </button>
                  <Menu
                    trigger={(p) => (
                      <Button variant="ghost" size="icon-sm" aria-label={`Actions for ${kb.name}`} {...p}>
                        <MoreHorizontal />
                      </Button>
                    )}
                    items={[
                      { label: "Rename", icon: <Pencil />, onSelect: () => setDialog({ mode: "edit", kb }) },
                      {
                        label: "Delete",
                        icon: <Trash2 />,
                        danger: true,
                        onSelect: async () => {
                          if (await confirm({ title: `Delete “${kb.name}”?`, description: "All of its entries are deleted too.", danger: true, confirmLabel: "Delete" })) remove.mutate(kb.id)
                        },
                      },
                    ]}
                  />
                </div>
              )
            })}
          </div>
          {selected && (
            <motion.div key={selected.id} initial={{ opacity: 0, x: 8 }} animate={{ opacity: 1, x: 0 }}>
              <div className="mb-4">
                <h2 className="text-xl font-semibold">{selected.name}</h2>
                {selected.description && <p className="text-sm text-muted">{selected.description}</p>}
              </div>
              <Entries kb={selected} />
            </motion.div>
          )}
        </div>
      )}
      <ResourceFormDialog
        open={!!dialog}
        onClose={() => setDialog(null)}
        title={dialog?.mode === "edit" ? "Edit knowledge base" : "New knowledge base"}
        fields={kbFields}
        initial={dialog?.kb ? { name: dialog.kb.name, description: dialog.kb.description ?? "" } : null}
        submitLabel={dialog?.mode === "edit" ? "Save" : "Create"}
        onSubmit={async (v) => {
          try {
            if (dialog?.mode === "edit" && dialog.kb) await knowledgeBaseApi.update(dialog.kb.id, v as { name: string })
            else {
              const kb = await knowledgeBaseApi.create(v as { name: string })
              if (kb?.id) setSelectedId(kb.id)
            }
            qc.invalidateQueries({ queryKey: ["knowledge-bases"] })
            toast.success(dialog?.mode === "edit" ? "Knowledge base saved" : "Knowledge base created")
          } catch (e) {
            toast.error(errorMessage(e))
            throw e
          }
        }}
      />
    </>
  )
}

function AgentKnowledgeEditor({ initial }: { initial: string }) {
  const [text, setText] = useState(initial)
  const save = useMutate((content: string) => aiApi.saveKnowledge({ content }), { success: "AI agent knowledge saved", invalidate: [["ai-knowledge"]] })
  const clear = useMutate(() => aiApi.deleteKnowledge(), { success: "AI agent knowledge cleared", invalidate: [["ai-knowledge"]], onSuccess: () => setText("") })
  return (
    <div className="space-y-3">
      <Textarea
        value={text}
        onChange={(e) => setText(e.target.value)}
        className="min-h-[260px] font-mono text-[13px]"
        placeholder={"About us: …\nOpening hours: …\nReturns: …\nThings the agent must never promise: …"}
        aria-label="AI agent knowledge"
      />
      <div className="flex items-center justify-between gap-2">
        <span className="text-xs tabular-nums text-muted">{formatNumber(text.length)} characters</span>
        <div className="flex gap-2">
          <Button
            variant="ghost"
            disabled={!initial}
            onClick={async () => {
              if (await confirm({ title: "Clear the AI agent's knowledge?", danger: true, confirmLabel: "Clear" })) clear.mutate(undefined)
            }}
          >
            Clear
          </Button>
          <Button loading={save.isPending} disabled={text === initial} onClick={() => save.mutate(text)}>
            Save knowledge
          </Button>
        </div>
      </div>
    </div>
  )
}

function AiAgent() {
  const k = useQuery({ queryKey: ["ai-knowledge"], queryFn: aiApi.knowledge })
  const [question, setQuestion] = useState("")
  const [thread, setThread] = useState<{ q: string; a: string }[]>([])
  const [busy, setBusy] = useState(false)
  const ask = async (e: React.FormEvent) => {
    e.preventDefault()
    const q = question.trim()
    if (!q) return
    setBusy(true)
    try {
      const res = await aiApi.ask({ question: q })
      setThread((t) => [...t, { q, a: res.answer }])
      setQuestion("")
    } catch (err) {
      toast.error(errorMessage(err))
    } finally {
      setBusy(false)
    }
  }
  return (
    <div className="grid gap-5 xl:grid-cols-[minmax(0,1.2fr)_minmax(0,1fr)]">
      <Card>
        <CardHeader title="What the AI agent knows" description="Free-form notes the agent reads before every reply, alongside your knowledge bases." />
        <CardBody>
          {k.isLoading ? (
            <Skeleton className="h-64" />
          ) : k.error ? (
            <ErrorState error={k.error} onRetry={() => k.refetch()} />
          ) : (
            <AgentKnowledgeEditor key={k.dataUpdatedAt} initial={k.data?.content ?? ""} />
          )}
        </CardBody>
      </Card>
      <Card className="flex flex-col">
        <CardHeader title="Try it" description="Ask what a customer might, and see how the agent answers." />
        <CardBody className="flex flex-1 flex-col gap-3">
          <div className="chat-wall scrollbar-thin flex min-h-[260px] flex-1 flex-col gap-2 overflow-y-auto rounded-xl p-3">
            {thread.length === 0 && !busy && (
              <div className="m-auto flex flex-col items-center gap-2 text-center text-sm text-muted">
                <Bot className="size-6 text-accent" />
                Ask a question to test the agent.
              </div>
            )}
            {thread.map((t, i) => (
              <div key={i} className="space-y-2">
                <motion.div initial={{ opacity: 0, y: 6 }} animate={{ opacity: 1, y: 0 }} className="ml-auto max-w-[85%] rounded-2xl rounded-br-md bg-bubble-out px-3 py-2 text-sm">
                  {t.q}
                </motion.div>
                <motion.div
                  initial={{ opacity: 0, y: 6 }}
                  animate={{ opacity: 1, y: 0 }}
                  transition={{ delay: 0.1 }}
                  className="max-w-[85%] whitespace-pre-wrap rounded-2xl rounded-bl-md bg-bubble-in px-3 py-2 text-sm shadow-soft"
                >
                  <span className="mb-0.5 flex items-center gap-1 text-[11px] font-medium text-accent">
                    <Sparkles className="size-3" /> AI agent
                  </span>
                  {t.a}
                </motion.div>
              </div>
            ))}
            {busy && (
              <div className="flex w-14 items-center justify-center gap-1 rounded-full bg-bubble-in py-2 shadow-soft">
                {[0, 1, 2].map((d) => (
                  <motion.span key={d} className="size-1.5 rounded-full bg-accent" animate={{ y: [0, -3, 0] }} transition={{ duration: 0.8, repeat: Infinity, delay: d * 0.15 }} />
                ))}
              </div>
            )}
          </div>
          <form onSubmit={ask} className="flex gap-2">
            <Input value={question} onChange={(e) => setQuestion(e.target.value)} placeholder="Do you ship to Canada?" aria-label="Question for the AI agent" />
            <Button type="submit" size="icon" aria-label="Ask" loading={busy}>
              <Send />
            </Button>
          </form>
        </CardBody>
      </Card>
    </div>
  )
}

export function KnowledgeBaseView() {
  const [tab, setTab] = useState<"kb" | "agent">("kb")
  return (
    <>
      <PageHeader title="Knowledge base" description="The answers your AI agent and team draw on when customers ask." />
      <Tabs<"kb" | "agent">
        className="mb-5"
        value={tab}
        onChange={setTab}
        items={[
          { value: "kb", label: "Knowledge bases" },
          { value: "agent", label: "AI agent" },
        ]}
      />
      {tab === "kb" ? <KnowledgeBases /> : <AiAgent />}
    </>
  )
}
