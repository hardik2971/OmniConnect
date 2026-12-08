"use client"

import { useRef, useState } from "react"
import { useRouter } from "next/navigation"
import { useQuery } from "@tanstack/react-query"
import { motion } from "framer-motion"
import { Bot, Copy, FileUp, MoreHorizontal, Plus, Sparkles, Trash2, Workflow } from "lucide-react"
import { toast } from "sonner"
import { botApi, chatbotTemplatesApi, aiApi } from "@/api/automations.api"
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
import { useList } from "@/hooks/use-list"
import { useMutate } from "@/hooks/use-mutate"
import { errorMessage } from "@/lib/http"
import { cn, formatNumber, humanize, timeAgo } from "@/lib/utils"
import type { BotFlow } from "@/types/models"

export function ChatbotsView() {
  const router = useRouter()
  const list = useList<BotFlow>(["bot-flows"], (p) => botApi.list(p), { perPage: 24 })
  const [creating, setCreating] = useState(false)
  const [aiOpen, setAiOpen] = useState(false)
  const [name, setName] = useState("")
  const [trigger, setTrigger] = useState("keyword")
  const [keywords, setKeywords] = useState<string[]>([])
  const [templateId, setTemplateId] = useState("")
  const [prompt, setPrompt] = useState("")
  const [aiBusy, setAiBusy] = useState(false)
  const fileRef = useRef<HTMLInputElement>(null)
  const templates = useQuery({ queryKey: ["chatbot-templates"], queryFn: chatbotTemplatesApi.list, enabled: creating })

  const inv = [["bot-flows"]]
  const create = useMutate(() => botApi.create({ name, trigger_type: trigger, keywords, template_id: templateId || undefined }), {
    success: "Chatbot created",
    invalidate: inv,
    onSuccess: (f) => router.push(`/automations/chatbots/builder?id=${f.id}`),
  })
  const toggle = useMutate((f: BotFlow) => botApi.update(f.id, { is_active: !f.is_active }), { invalidate: inv })
  const duplicate = useMutate((id: string) => botApi.duplicate(id), { success: "Chatbot duplicated", invalidate: inv })
  const remove = useMutate((id: string) => botApi.remove(id), { success: "Chatbot deleted", invalidate: inv })

  const importJson = async (file: File) => {
    try {
      const json = JSON.parse(await file.text())
      const f = await botApi.import({ name: json.name ?? file.name.replace(/\.json$/, ""), nodes: json.nodes ?? [], edges: json.edges ?? [] })
      toast.success("Chatbot imported")
      router.push(`/automations/chatbots/builder?id=${f.id}`)
    } catch (e) {
      toast.error(e instanceof SyntaxError ? "That file isn't valid JSON." : errorMessage(e))
    }
  }

  const generate = async () => {
    setAiBusy(true)
    try {
      const flow = await aiApi.generateFlow({ prompt })
      const f = await botApi.import({ name: prompt.slice(0, 40), nodes: flow.nodes, edges: flow.edges })
      toast.success("Draft chatbot generated. Review it before turning it on.")
      router.push(`/automations/chatbots/builder?id=${f.id}`)
    } catch (e) {
      toast.error(errorMessage(e))
    } finally {
      setAiBusy(false)
    }
  }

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
            <input ref={fileRef} type="file" accept="application/json,.json" hidden onChange={(e) => e.target.files?.[0] && importJson(e.target.files[0])} />
            <Button variant="accent" onClick={() => setAiOpen(true)}>
              <Sparkles /> Generate with AI
            </Button>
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
          description="Start from a template like order tracking or FAQs, or describe what you need and let AI draft the flow."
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
              onClick={() => router.push(`/automations/chatbots/builder?id=${f.id}`)}
              className="group cursor-pointer rounded-[var(--radius-lg)] border border-border bg-surface p-4 shadow-soft transition-shadow hover:shadow-lift"
            >
              <div className="flex items-start gap-3">
                <span className={cn("flex size-10 items-center justify-center rounded-xl", f.is_active ? "bg-accent text-accent-fg" : "bg-surface-2 text-muted")}>
                  <Workflow className="size-5" />
                </span>
                <div className="min-w-0 flex-1">
                  <h3 className="truncate font-sans font-semibold">{f.name}</h3>
                  <p className="text-xs text-muted">Edited {timeAgo(f.updated_at ?? f.created_at)}</p>
                </div>
                <div onClick={(e) => e.stopPropagation()} className="flex items-center gap-1">
                  <Switch checked={!!f.is_active} onCheckedChange={() => toggle.mutate(f)} label={f.is_active ? "Turn off" : "Turn on"} />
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
                          if (await confirm({ title: `Delete ${f.name}?`, danger: true, confirmLabel: "Delete" })) remove.mutate(f.id)
                        },
                      },
                    ]}
                  />
                </div>
              </div>
              {f.description && <p className="mt-3 line-clamp-2 text-[13px] text-muted">{f.description}</p>}
              <div className="mt-4 flex flex-wrap items-center gap-1.5">
                <Badge tone={f.is_active ? "success" : "neutral"} dot>
                  {f.is_active ? "Live" : "Off"}
                </Badge>
                {f.trigger_type && <Badge tone="info">{humanize(f.trigger_type)}</Badge>}
                {f.keywords?.slice(0, 3).map((k) => (
                  <Badge key={k} tone="accent">
                    {k}
                  </Badge>
                ))}
                <span className="ml-auto text-xs text-muted tabular-nums">{formatNumber(f.runs_count)} runs</span>
              </div>
            </motion.article>
          ))}
        </div>
      )}

      <Dialog
        open={creating}
        onClose={() => setCreating(false)}
        title="New chatbot"
        footer={
          <>
            <Button variant="ghost" onClick={() => setCreating(false)}>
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
            <Input value={name} onChange={(e) => setName(e.target.value)} placeholder="Order tracking" />
          </Field>
          <Field label="Starts when">
            <Select value={trigger} onChange={(e) => setTrigger(e.target.value)}>
              <option value="keyword">A message matches a keyword</option>
              <option value="any_message">Any new conversation starts</option>
              <option value="manual">An agent or rule starts it</option>
            </Select>
          </Field>
          {trigger === "keyword" && (
            <Field label="Keywords" hint="Matched case-insensitively against the whole message.">
              <ChipInput value={keywords} onChange={setKeywords} placeholder="track, order status" />
            </Field>
          )}
          <Field label="Start from">
            <Select value={templateId} onChange={(e) => setTemplateId(e.target.value)}>
              <option value="">A blank canvas</option>
              {templates.data?.map((t) => (
                <option key={t.id} value={t.id}>
                  {t.name}
                </option>
              ))}
            </Select>
          </Field>
        </div>
      </Dialog>

      <Dialog
        open={aiOpen}
        onClose={() => setAiOpen(false)}
        title="Generate a chatbot with AI"
        description="Describe what the bot should do. You'll get an editable draft, switched off until you turn it on."
        footer={
          <>
            <Button variant="ghost" onClick={() => setAiOpen(false)}>
              Cancel
            </Button>
            <Button variant="accent" loading={aiBusy} disabled={prompt.trim().length < 10} onClick={generate}>
              <Sparkles /> Generate draft
            </Button>
          </>
        }
      >
        <Textarea
          value={prompt}
          onChange={(e) => setPrompt(e.target.value)}
          className="min-h-[120px]"
          placeholder="Greet the customer, ask whether they want to track an order, browse products or talk to a person. For tracking, ask for the order number and hand over to the support team."
        />
      </Dialog>
    </>
  )
}
