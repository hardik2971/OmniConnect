"use client"

import { useCallback, useRef, useState } from "react"
import { useRouter } from "next/navigation"
import { useQuery } from "@tanstack/react-query"
import { motion } from "framer-motion"
import { Bot, Copy, FileUp, LayoutTemplate, MoreHorizontal, Plus, Sparkles, Trash2, Workflow } from "lucide-react"
import { toast } from "sonner"
import { aiApi, botApi, chatbotTemplatesApi, type BotFlowFields, type BotGraphEdge, type BotGraphNode, type ChatbotTemplate } from "@/api/automations.api"
import { Button } from "@/components/ui/button"
import { Dialog } from "@/components/ui/dialog"
import { Field, Input, Select, Textarea } from "@/components/ui/input"
import { Menu } from "@/components/ui/menu"
import { Switch } from "@/components/ui/switch"
import { Skeleton } from "@/components/ui/skeleton"
import { Badge } from "@/components/ui/badge"
import { ChipInput } from "@/components/shared/chip-input"
import { PageHeader } from "@/components/shared/page-header"
import { EmptyState, ErrorState } from "@/components/shared/states"
import { confirm } from "@/components/shared/confirm"
import { AutomationsNav } from "@/components/automations/automations-nav"
import { flowProblems, generatedGraph, templateGraph, toCanvas } from "@/components/bot-builder/graph"
import { isNodeKind } from "@/components/bot-builder/node-types"
import { useAiEnabled } from "@/hooks/use-ai-enabled"
import { useList } from "@/hooks/use-list"
import { useMutate } from "@/hooks/use-mutate"
import { ApiError, errorMessage } from "@/lib/http"
import { cn, formatNumber, timeAgo } from "@/lib/utils"
import type { BotFlow } from "@/types/models"

type Graph = { nodes: BotGraphNode[]; edges: BotGraphEdge[] }

const AI_NOT_CONFIGURED = "AI isn't configured on this workspace yet, so flows can't be generated. Start from a template or a blank canvas instead."

/** Import a graph as a new draft; a taken name gets a numbered variant instead of failing. */
async function importDraft(fields: BotFlowFields, graph: Graph): Promise<BotFlow> {
  const base = fields.name.trim().slice(0, 240)
  for (let n = 1; n <= 20; n++) {
    try {
      return await botApi.import({ ...fields, name: n === 1 ? base : `${base} (${n})`, is_active: false, ...graph })
    } catch (e) {
      if (!(e instanceof ApiError && e.status === 409)) throw e
    }
  }
  throw new Error("A chatbot with this name already exists. Choose another name.")
}

/** An exported chatbot JSON (this builder's export, the API import shape, or a template's flow). */
function parseExport(json: unknown, fallbackName: string): { fields: BotFlowFields; graph: Graph } {
  const o = (json && typeof json === "object" ? json : {}) as Record<string, unknown>
  const src = (o.flow && typeof o.flow === "object" ? o.flow : o) as Record<string, unknown>
  const rawNodes = Array.isArray(src.nodes) ? (src.nodes as Record<string, unknown>[]) : []
  const rawEdges = Array.isArray(src.edges) ? (src.edges as Record<string, unknown>[]) : []
  if (!rawNodes.length || !rawNodes.every((n) => isNodeKind(n.node_type) && (n.client_id || n.id))) throw new Error("This file isn't a chatbot export.")
  const nodes = rawNodes.map<BotGraphNode>((n) => {
    const { id, client_id, node_type, position_x, position_y, is_start_node, ...rest } = n
    delete rest.media
    return { ...rest, client_id: String(client_id ?? id), node_type: String(node_type), position_x: Number(position_x ?? 0), position_y: Number(position_y ?? 0), is_start_node: !!is_start_node }
  })
  const edges = rawEdges
    .filter((e) => e.source_node_id && e.target_node_id)
    .map<BotGraphEdge>((e, i) => ({
      source_node_id: String(e.source_node_id),
      target_node_id: String(e.target_node_id),
      condition_value: typeof e.condition_value === "string" ? e.condition_value : null,
      sort_order: i,
    }))
  return {
    fields: {
      name: typeof o.name === "string" && o.name.trim() ? o.name : fallbackName,
      description: typeof o.description === "string" ? o.description : null,
      trigger_keywords: Array.isArray(o.trigger_keywords) ? (o.trigger_keywords as unknown[]).filter((k): k is string => typeof k === "string") : null,
      trigger_match: o.trigger_match === "contains" ? "contains" : "exact",
    },
    graph: { nodes, edges },
  }
}

export function ChatbotsView() {
  const router = useRouter()
  const list = useList<BotFlow>(["bot-flows"], (p) => botApi.list(p), { perPage: 24 })
  const [creating, setCreating] = useState(false)
  const [aiOpen, setAiOpen] = useState(false)
  const [name, setName] = useState("")
  const [keywords, setKeywords] = useState<string[]>([])
  const [match, setMatch] = useState<"exact" | "contains">("exact")
  const [templateId, setTemplateId] = useState("")
  const [goal, setGoal] = useState("")
  const [aiBusy, setAiBusy] = useState(false)
  const fileRef = useRef<HTMLInputElement>(null)
  const templates = useQuery({ queryKey: ["chatbot-templates"], queryFn: chatbotTemplatesApi.list, enabled: creating })
  const aiEnabled = useAiEnabled()

  const closeCreate = useCallback(() => setCreating(false), [])
  const closeAi = useCallback(() => setAiOpen(false), [])
  const open = (f: BotFlow) => router.push(`/automations/chatbots/builder?id=${f.id}`)

  const inv = [["bot-flows"]]
  const create = useMutate(
    async () => {
      const fields: BotFlowFields = { name: name.trim(), trigger_keywords: keywords.length ? keywords : null, trigger_match: match, is_active: false }
      const template = (templates.data ?? []).find((t) => t.id === templateId)
      if (!template) return botApi.create(fields)
      return importDraft({ ...fields, description: template.description ?? null }, templateGraph(template))
    },
    {
      success: "Chatbot created as a draft",
      invalidate: inv,
      onSuccess: (f) => {
        setCreating(false)
        setName("")
        setKeywords([])
        setTemplateId("")
        open(f)
      },
    },
  )
  const toggle = useMutate((f: BotFlow) => botApi.update(f.id, { is_active: !f.is_active }), {
    invalidate: inv,
    success: (f) => (f.is_active ? "Chatbot is live" : "Chatbot switched to draft"),
  })
  const duplicate = useMutate((id: string) => botApi.duplicate(id), { success: "Chatbot duplicated", invalidate: inv })
  const remove = useMutate((id: string) => botApi.remove(id), { success: "Chatbot deleted", invalidate: inv })

  const setLive = (f: BotFlow) => {
    if (!f.is_active) {
      const canvas = toCanvas(f)
      const problems = flowProblems(canvas.nodes, canvas.edges)
      if (problems.length) {
        toast.error(`“${f.name}” can't go live yet. ${problems.slice(0, 3).join(" ")}${problems.length > 3 ? ` (+${problems.length - 3} more)` : ""} Open the builder to fix it.`)
        return
      }
    }
    toggle.mutate(f)
  }

  const importJson = async (file: File) => {
    try {
      const { fields, graph } = parseExport(JSON.parse(await file.text()), file.name.replace(/\.json$/i, ""))
      const f = await importDraft(fields, graph)
      list.refetch()
      toast.success("Chatbot imported as a draft")
      open(f)
    } catch (e) {
      toast.error(e instanceof SyntaxError ? "That file isn't valid JSON." : errorMessage(e))
    }
  }

  const generate = async () => {
    setAiBusy(true)
    try {
      const flow = await aiApi.generateFlow({ goal: goal.trim() })
      if (flow.available === false) {
        toast.error(AI_NOT_CONFIGURED)
        return
      }
      if (!flow.nodes?.length) throw new Error("The AI couldn't draft a flow from that. Try describing it differently.")
      const f = await importDraft({ name: flow.name || goal.trim().slice(0, 60), description: flow.description || null }, generatedGraph(flow))
      list.refetch()
      setAiOpen(false)
      setGoal("")
      toast.success("Draft chatbot generated. Review it before making it live.")
      open(f)
    } catch (e) {
      toast.error(e instanceof ApiError && e.status === 501 ? AI_NOT_CONFIGURED : errorMessage(e))
    } finally {
      setAiBusy(false)
    }
  }

  const chosen: ChatbotTemplate | undefined = (templates.data ?? []).find((t) => t.id === templateId)

  return (
    <>
      <PageHeader
        title="Chatbots"
        description="Visual flows that answer, qualify and route customers around the clock."
        actions={
          <>
            <Button variant="outline" onClick={() => fileRef.current?.click()}>
              <FileUp /> Import
            </Button>
            <input
              ref={fileRef}
              type="file"
              accept="application/json,.json"
              hidden
              onChange={(e) => {
                const f = e.target.files?.[0]
                e.target.value = ""
                if (f) void importJson(f)
              }}
            />
            {aiEnabled && (
              <Button variant="accent" onClick={() => setAiOpen(true)}>
                <Sparkles /> Generate with AI
              </Button>
            )}
            <Button onClick={() => setCreating(true)}>
              <Plus /> New chatbot
            </Button>
          </>
        }
      >
        <AutomationsNav />
      </PageHeader>

      {list.isLoading ? (
        <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
          {Array.from({ length: 6 }).map((_, i) => (
            <Skeleton key={i} className="h-44 rounded-[var(--radius-lg)]" />
          ))}
        </div>
      ) : list.error ? (
        <ErrorState error={list.error} onRetry={() => list.refetch()} />
      ) : list.items.length === 0 ? (
        <EmptyState
          icon={<Bot />}
          title="No chatbots yet"
          description="Start from a template like lead qualification or FAQs, or describe what you need and let AI draft the flow."
          action={
            <Button onClick={() => setCreating(true)}>
              <Plus /> Build your first chatbot
            </Button>
          }
        />
      ) : (
        <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
          {list.items.map((f, i) => (
            <motion.article
              key={f.id}
              initial={{ opacity: 0, y: 12 }}
              animate={{ opacity: 1, y: 0 }}
              transition={{ delay: Math.min(i * 0.04, 0.3) }}
              whileHover={{ y: -3 }}
              onClick={() => open(f)}
              className="group cursor-pointer rounded-[var(--radius-lg)] border border-border bg-surface p-4 shadow-soft transition-shadow hover:shadow-lift"
            >
              <div className="flex items-start gap-3">
                <span className={cn("flex size-10 items-center justify-center rounded-xl", f.is_active ? "bg-accent text-accent-fg" : "bg-surface-2 text-muted")}>
                  <Workflow className="size-5" />
                </span>
                <div className="min-w-0 flex-1">
                  <h3 className="truncate font-sans font-semibold">{f.name}</h3>
                  <p className="text-xs text-muted">
                    {(f.nodes?.length ?? 0) === 1 ? "1 step" : `${f.nodes?.length ?? 0} steps`} · Edited {timeAgo(f.updated_at ?? f.created_at)}
                  </p>
                </div>
                <div onClick={(e) => e.stopPropagation()} className="flex items-center gap-1">
                  <Switch checked={!!f.is_active} disabled={toggle.isPending} onCheckedChange={() => setLive(f)} label={f.is_active ? "Switch to draft" : "Make live"} />
                  <Menu
                    trigger={(p) => (
                      <Button variant="ghost" size="icon-sm" aria-label="Chatbot actions" {...p}>
                        <MoreHorizontal />
                      </Button>
                    )}
                    items={[
                      { label: "Duplicate", icon: <Copy />, onSelect: () => duplicate.mutate(f.id) },
                      {
                        label: "Delete",
                        icon: <Trash2 />,
                        danger: true,
                        onSelect: async () => {
                          if (await confirm({ title: `Delete ${f.name}?`, description: "Conversations running this chatbot go back to the inbox.", danger: true, confirmLabel: "Delete" }))
                            remove.mutate(f.id)
                        },
                      },
                    ]}
                  />
                </div>
              </div>
              {f.description && <p className="mt-3 line-clamp-2 text-[13px] text-muted">{f.description}</p>}
              <div className="mt-4 flex flex-wrap items-center gap-1.5">
                <Badge tone={f.is_active ? "success" : "neutral"} dot>
                  {f.is_active ? "Live" : "Draft"}
                </Badge>
                {(f.trigger_keywords ?? []).slice(0, 3).map((k) => (
                  <Badge key={k} tone="accent">
                    {k}
                  </Badge>
                ))}
                {(f.trigger_keywords?.length ?? 0) > 3 && <Badge tone="neutral">+{(f.trigger_keywords?.length ?? 0) - 3}</Badge>}
                <span className="ml-auto text-xs text-muted tabular-nums" title={`${formatNumber(f.steps_finished ?? 0)} went past the first step`}>
                  {formatNumber(f.triggered ?? 0)} started · {formatNumber(f.finished ?? 0)} finished
                </span>
              </div>
            </motion.article>
          ))}
        </div>
      )}

      <Dialog
        open={creating}
        onClose={closeCreate}
        title="New chatbot"
        description="It starts as a draft. Make it live from the builder once the flow is ready."
        size="lg"
        footer={
          <>
            <Button variant="ghost" onClick={closeCreate}>
              Cancel
            </Button>
            <Button disabled={!name.trim()} loading={create.isPending} onClick={() => create.mutate(undefined)}>
              Create and open builder
            </Button>
          </>
        }
      >
        <div className="space-y-4">
          <Field label="Name" required>
            <Input value={name} maxLength={255} onChange={(e) => setName(e.target.value)} placeholder="Order tracking bot" data-autofocus />
          </Field>
          <Field label="Start keywords" hint="When the chatbot is live, a message matching one of these starts it. Leave empty to start it only from a rule or an agent.">
            <ChipInput value={keywords} onChange={setKeywords} placeholder="track, order status" />
          </Field>
          {keywords.length > 0 && (
            <Field label="Match">
              <Select value={match} onChange={(e) => setMatch(e.target.value as "exact" | "contains")}>
                <option value="exact">The whole message is the keyword</option>
                <option value="contains">The message contains the keyword</option>
              </Select>
            </Field>
          )}
          <Field label="Start from">
            {templates.isLoading ? (
              <Skeleton className="h-24" />
            ) : (
              <div className="grid max-h-72 gap-2 overflow-y-auto sm:grid-cols-2">
                {[{ id: "", name: "Blank canvas", description: "Build the flow step by step.", category: null } as Pick<ChatbotTemplate, "id" | "name" | "description" | "category">, ...(templates.data ?? [])].map((t) => (
                  <button
                    key={t.id || "blank"}
                    type="button"
                    onClick={() => setTemplateId(t.id)}
                    className={cn(
                      "rounded-lg border p-3 text-left transition-colors",
                      templateId === t.id ? "border-primary bg-primary-soft/40" : "border-border hover:bg-surface-2",
                    )}
                  >
                    <span className="flex items-center gap-2 text-sm font-medium">
                      <LayoutTemplate className="size-4 text-primary" /> {t.name}
                    </span>
                    {t.category && <span className="mt-0.5 block text-[11px] text-muted">{t.category}</span>}
                    {t.description && <span className="mt-1 line-clamp-2 block text-xs text-muted">{t.description}</span>}
                  </button>
                ))}
              </div>
            )}
          </Field>
          {chosen && <p className="text-xs text-muted">“{chosen.name}” adds {chosen.flow?.nodes?.length ?? 0} ready-made steps you can edit.</p>}
        </div>
      </Dialog>

      <Dialog
        open={aiOpen}
        onClose={closeAi}
        title="Generate a chatbot with AI"
        description="Describe what the bot should do. You'll get an editable draft that stays off until you make it live."
        footer={
          <>
            <Button variant="ghost" onClick={closeAi}>
              Cancel
            </Button>
            <Button variant="accent" loading={aiBusy} disabled={goal.trim().length < 10} onClick={generate}>
              <Sparkles /> Generate draft
            </Button>
          </>
        }
      >
        <Textarea
          value={goal}
          maxLength={1000}
          onChange={(e) => setGoal(e.target.value)}
          className="min-h-[120px]"
          placeholder="Greet the customer, ask whether they want to track an order, browse products or talk to a person. For tracking, ask for the order number and mark the chat pending for the support team."
        />
      </Dialog>
    </>
  )
}
