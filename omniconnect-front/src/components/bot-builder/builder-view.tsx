"use client"

import { useCallback, useEffect, useMemo, useState, useSyncExternalStore } from "react"
import Link from "next/link"
import { useSearchParams } from "next/navigation"
import { useQuery, useQueryClient } from "@tanstack/react-query"
import {
  addEdge, Background, BackgroundVariant, Controls, MiniMap, ReactFlow, ReactFlowProvider, useEdgesState, useNodesState, useReactFlow,
  type Connection, type Edge,
} from "@xyflow/react"
import "@xyflow/react/dist/style.css"
import { AnimatePresence, motion } from "framer-motion"
import { AlertTriangle, ArrowLeft, Download, Plus, Save, Settings2, X } from "lucide-react"
import { toast } from "sonner"
import { botApi } from "@/api/automations.api"
import { Button } from "@/components/ui/button"
import { Switch } from "@/components/ui/switch"
import { Skeleton } from "@/components/ui/skeleton"
import { Dialog, Sheet } from "@/components/ui/dialog"
import { Field, Select, Textarea } from "@/components/ui/input"
import { ChipInput } from "@/components/shared/chip-input"
import { ErrorState } from "@/components/shared/states"
import { BotNode } from "@/components/bot-builder/bot-node"
import { Inspector } from "@/components/bot-builder/inspector"
import { NODE_SPECS, PALETTE_GROUPS, outputsFor, rows, text, type BotNodeKind } from "@/components/bot-builder/node-types"
import { edgeDefaults, flowProblems, toCanvas, toGraph, type FlowNode } from "@/components/bot-builder/graph"
import { errorMessage } from "@/lib/http"
import { cn, downloadBlob, uid } from "@/lib/utils"
import type { BotFlow } from "@/types/models"

/** md and up: palette and inspector sit beside the canvas; below md they open as sheets. */
const MD = "(min-width: 768px)"
function useIsDesktop() {
  return useSyncExternalStore(
    (cb) => {
      const m = window.matchMedia(MD)
      m.addEventListener("change", cb)
      return () => m.removeEventListener("change", cb)
    },
    () => window.matchMedia(MD).matches,
    () => true,
  )
}

function StepPalette({ onAdd }: { onAdd: (kind: BotNodeKind) => void }) {
  return (
    <>
      <p className="mb-2 px-1 text-[13px] text-muted">Click a step to add it after the selected one, or drag it onto the canvas.</p>
      {PALETTE_GROUPS.map((g) => (
        <div key={g} className="mb-3">
          <p className="px-1 pb-1 text-xs font-medium text-muted">{g}</p>
          {Object.values(NODE_SPECS)
            .filter((s) => s.group === g && s.kind !== "start")
            .map((s) => (
              <button
                key={s.kind}
                draggable
                onDragStart={(e) => e.dataTransfer.setData("application/oc-node", s.kind)}
                onClick={() => onAdd(s.kind)}
                className="mb-1 flex w-full items-center gap-2.5 rounded-lg border border-transparent px-2 py-1.5 text-left text-sm transition-colors hover:border-border hover:bg-surface-2 active:cursor-grabbing pointer-coarse:py-2.5"
              >
                <s.icon className="size-4 shrink-0 text-primary" />
                <span>
                  <span className="block font-medium leading-tight">{s.label}</span>
                  <span className="block text-[11px] leading-tight text-muted">{s.description}</span>
                </span>
              </button>
            ))}
        </div>
      ))}
    </>
  )
}

const nodeTypes = Object.fromEntries(Object.keys(NODE_SPECS).map((k) => [k, BotNode]))
const NODE_W = 240
const GAP_X = 300
const GAP_Y = 190

/** First output of a node that has no edge yet (null when every output is wired). */
function freeHandle(node: FlowNode, edges: Edge[]): string | null {
  const outs = outputsFor(node.type as BotNodeKind, node.data)
  return outs.find((o) => !edges.some((e) => e.source === node.id && (e.sourceHandle ?? "next") === o.id))?.id ?? null
}

/** Nudge a position down until it doesn't overlap another node. */
function freeSpot(pos: { x: number; y: number }, nodes: FlowNode[]) {
  const p = { ...pos }
  for (let i = 0; i < 50 && nodes.some((n) => Math.abs(n.position.x - p.x) < NODE_W + 20 && Math.abs(n.position.y - p.y) < GAP_Y - 20); i++) p.y += GAP_Y
  return p
}

function SettingsDialog({ flow, open, onClose, onSaved }: { flow: BotFlow; open: boolean; onClose: () => void; onSaved: (f: BotFlow) => void }) {
  const [keywords, setKeywords] = useState<string[]>(flow.trigger_keywords ?? [])
  const [match, setMatch] = useState<"exact" | "contains">(flow.trigger_match === "contains" ? "contains" : "exact")
  const [description, setDescription] = useState(flow.description ?? "")
  const [busy, setBusy] = useState(false)
  const save = async () => {
    setBusy(true)
    try {
      onSaved(await botApi.update(flow.id, { trigger_keywords: keywords, trigger_match: match, description: description.trim() || null }))
      toast.success("Chatbot settings saved")
      onClose()
    } catch (e) {
      toast.error(errorMessage(e))
    } finally {
      setBusy(false)
    }
  }
  return (
    <Dialog
      open={open}
      onClose={onClose}
      title="Chatbot settings"
      footer={
        <>
          <Button variant="ghost" onClick={onClose}>
            Cancel
          </Button>
          <Button loading={busy} onClick={save}>
            Save settings
          </Button>
        </>
      }
    >
      <div className="space-y-4">
        <Field label="Start keywords" hint="While the chatbot is live, a customer message matching one of these starts it. Leave empty to start it only from a rule or an agent.">
          <ChipInput value={keywords} onChange={setKeywords} placeholder="track, order status" />
        </Field>
        <Field label="Match">
          <Select value={match} onChange={(e) => setMatch(e.target.value as "exact" | "contains")}>
            <option value="exact">The whole message is the keyword</option>
            <option value="contains">The message contains the keyword</option>
          </Select>
        </Field>
        <Field label="Description">
          <Textarea value={description} onChange={(e) => setDescription(e.target.value)} className="min-h-[70px]" maxLength={5000} />
        </Field>
      </div>
    </Dialog>
  )
}

function Canvas({ flow: initialFlow }: { flow: BotFlow }) {
  const qc = useQueryClient()
  const [flow, setFlow] = useState(initialFlow)
  const initial = useMemo(() => toCanvas(initialFlow), [initialFlow])
  const [nodes, setNodes, onNodesChange] = useNodesState<FlowNode>(initial.nodes)
  const [edges, setEdges, onEdgesChange] = useEdgesState<Edge>(initial.edges)
  const [selectedId, setSelectedId] = useState<string | null>(null)
  const [active, setActive] = useState(!!initialFlow.is_active)
  const [name, setName] = useState(initialFlow.name)
  const [saving, setSaving] = useState(false)
  const [toggling, setToggling] = useState(false)
  const [dirty, setDirty] = useState(false)
  const [issuesOpen, setIssuesOpen] = useState(false)
  const [settingsOpen, setSettingsOpen] = useState(false)
  const rf = useReactFlow()
  const selected = nodes.find((n) => n.id === selectedId) ?? null
  const isDesktop = useIsDesktop()
  const [paletteOpen, setPaletteOpen] = useState(false)
  const problems = useMemo(() => flowProblems(nodes, edges), [nodes, edges])
  const variables = useMemo(
    () =>
      Array.from(
        new Set(
          nodes.flatMap((n) => [
            text(n.data.save_variable),
            ...rows<{ variableName?: string }>(n.data.webhook_response_variables).map((r) => text(r.variableName)),
            ...rows<{ type?: string; attribute?: string }>(n.data.attribute_updates).map((u) => text(u.attribute)),
          ]),
        ),
      ).filter(Boolean),
    [nodes],
  )

  useEffect(() => {
    if (!dirty) return
    const warn = (e: BeforeUnloadEvent) => e.preventDefault()
    window.addEventListener("beforeunload", warn)
    return () => window.removeEventListener("beforeunload", warn)
  }, [dirty])

  const onConnect = useCallback(
    (c: Connection) => {
      if (!c.source || !c.target || c.source === c.target) return
      const handle = c.sourceHandle ?? "next"
      // One edge per output: re-wiring an output replaces its old edge.
      setEdges((eds) => addEdge({ ...c, sourceHandle: handle, id: `e-${uid()}`, ...edgeDefaults }, eds.filter((e) => !(e.source === c.source && (e.sourceHandle ?? "next") === handle))))
      setDirty(true)
    },
    [setEdges],
  )

  const addNode = (kind: BotNodeKind, dropAt?: { x: number; y: number }) => {
    const id = `${kind}-${uid().slice(0, 8)}`
    const data = NODE_SPECS[kind].defaults()
    // Anchor: the selected step, else the right-most step that still has a free output.
    const anchor =
      (selectedId ? nodes.find((n) => n.id === selectedId) : undefined) ??
      [...nodes].filter((n) => freeHandle(n, edges)).sort((a, b) => b.position.x - a.position.x || b.position.y - a.position.y)[0]
    const base = dropAt ?? (anchor ? { x: anchor.position.x + GAP_X, y: anchor.position.y } : rf.screenToFlowPosition({ x: window.innerWidth / 2, y: window.innerHeight / 2 }))
    const position = freeSpot(base, nodes)
    const handle = !dropAt && anchor ? freeHandle(anchor, edges) : null
    setNodes((ns) => [...ns.map((n) => ({ ...n, selected: false })), { id, type: kind, position, data, selected: true }])
    if (anchor && handle) setEdges((es) => [...es, { id: `e-${uid()}`, source: anchor.id, sourceHandle: handle, target: id, ...edgeDefaults }])
    setSelectedId(id)
    setDirty(true)
  }

  const persist = useCallback(async () => {
    const graph = toGraph(nodes, edges)
    if (name.trim() && name.trim() !== flow.name) await botApi.update(flow.id, { name: name.trim() })
    const saved = await botApi.save(flow.id, graph)
    const next = toCanvas(saved)
    // Keep the canvas where the user left it: saved nodes get server ids, positions are unchanged.
    setNodes(next.nodes)
    setEdges(next.edges)
    setSelectedId(null)
    setFlow((f) => ({ ...f, ...saved, name: name.trim() || f.name }))
    setDirty(false)
    qc.invalidateQueries({ queryKey: ["bot-flows"] })
    return saved
  }, [nodes, edges, name, flow.id, flow.name, qc, setNodes, setEdges])

  const save = useCallback(async () => {
    if (!name.trim()) {
      toast.error("Give the chatbot a name first.")
      return
    }
    setSaving(true)
    try {
      await persist()
      toast.success(problems.length ? "Chatbot saved as a draft. Fix the highlighted steps before going live." : "Chatbot saved")
    } catch (e) {
      toast.error(errorMessage(e))
    } finally {
      setSaving(false)
    }
  }, [persist, problems.length, name])

  useEffect(() => {
    const onKey = (e: KeyboardEvent) => {
      if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === "s") {
        e.preventDefault()
        void save()
      }
    }
    window.addEventListener("keydown", onKey)
    return () => window.removeEventListener("keydown", onKey)
  }, [save])

  const toggleActive = async (v: boolean) => {
    if (v && problems.length) {
      setIssuesOpen(true)
      toast.error(`Fix ${problems.length === 1 ? "this" : `these ${problems.length} issues`} before going live: ${problems[0]}`)
      return
    }
    setToggling(true)
    try {
      if (v && dirty) await persist()
      await botApi.update(flow.id, { is_active: v })
      setActive(v)
      toast.success(v ? "Chatbot is live" : "Chatbot switched to draft")
      qc.invalidateQueries({ queryKey: ["bot-flows"] })
    } catch (e) {
      toast.error(errorMessage(e))
    } finally {
      setToggling(false)
    }
  }

  const exportJson = () => {
    const graph = toGraph(nodes, edges)
    const body = { name, description: flow.description ?? null, trigger_keywords: flow.trigger_keywords ?? null, trigger_match: flow.trigger_match ?? "exact", ...graph }
    downloadBlob(new Blob([JSON.stringify(body, null, 2)], { type: "application/json" }), `${name || "chatbot"}.json`)
  }

  const inspector = selected ? (
    <Inspector
      flowId={flow.id}
      node={selected}
      variables={variables}
      onChange={(data) => {
        const outs = outputsFor(selected.type as BotNodeKind, data).map((o) => o.id)
        setNodes((ns) => ns.map((n) => (n.id === selected.id ? { ...n, data } : n)))
        // Drop edges whose output disappeared (a removed button, rule or status code).
        setEdges((es) => es.filter((e) => e.source !== selected.id || outs.includes(e.sourceHandle ?? "next")))
        setDirty(true)
      }}
      onDelete={() => {
        setNodes((ns) => ns.filter((n) => n.id !== selected.id))
        setEdges((es) => es.filter((e) => e.source !== selected.id && e.target !== selected.id))
        setSelectedId(null)
        setDirty(true)
      }}
    />
  ) : null

  return (
    <div className="flex h-[calc(100dvh-4rem)] min-h-0 flex-col">
      <div className="flex flex-wrap items-center gap-3 border-b border-border bg-surface px-4 py-2.5">
        <Link href="/automations/chatbots" className="rounded-md p-1.5 text-muted hover:bg-surface-2 hover:text-fg pointer-coarse:p-3" aria-label="Back to chatbots">
          <ArrowLeft className="size-4" />
        </Link>
        <input
          value={name}
          maxLength={255}
          onChange={(e) => {
            setName(e.target.value)
            setDirty(true)
          }}
          aria-label="Chatbot name"
          className="min-w-0 flex-1 basis-40 rounded-md bg-transparent px-1.5 py-1 font-display text-lg font-semibold outline-none hover:bg-surface-2 focus:bg-surface-2"
        />
        {problems.length > 0 && (
          <button onClick={() => setIssuesOpen((o) => !o)} className="inline-flex items-center gap-1.5 rounded-md px-2 py-1 text-xs font-medium text-warning hover:bg-warning/10">
            <AlertTriangle className="size-3.5" /> {problems.length} to fix
          </button>
        )}
        <Button variant="outline" size="sm" className="md:hidden" onClick={() => setPaletteOpen(true)}>
          <Plus /> Add step
        </Button>
        <label className="flex items-center gap-2 text-sm">
          <Switch checked={active} disabled={toggling} onCheckedChange={toggleActive} label={active ? "Switch chatbot to draft" : "Make chatbot live"} /> {active ? "Live" : "Draft"}
        </label>
        <Button variant="ghost" size="icon-sm" aria-label="Chatbot settings" onClick={() => setSettingsOpen(true)}>
          <Settings2 />
        </Button>
        <Button variant="ghost" size="icon-sm" aria-label="Export as JSON" onClick={exportJson}>
          <Download />
        </Button>
        <Button onClick={save} loading={saving} variant={dirty ? "primary" : "outline"}>
          <Save /> {dirty ? "Save changes" : "Saved"}
        </Button>
      </div>
      <AnimatePresence initial={false}>
        {issuesOpen && problems.length > 0 && (
          <motion.div
            initial={{ height: 0, opacity: 0 }}
            animate={{ height: "auto", opacity: 1 }}
            exit={{ height: 0, opacity: 0 }}
            className="overflow-hidden border-b border-warning/30 bg-warning/5"
          >
            <div className="flex items-start gap-3 px-4 py-2.5 text-sm">
              <AlertTriangle className="mt-0.5 size-4 shrink-0 text-warning" />
              <div className="min-w-0 flex-1">
                <p className="font-medium">Before this chatbot can go live:</p>
                <ul className="mt-1 list-disc space-y-0.5 pl-5 text-[13px] text-muted">
                  {problems.map((p) => (
                    <li key={p}>{p}</li>
                  ))}
                </ul>
              </div>
              <Button variant="ghost" size="icon-sm" aria-label="Hide" onClick={() => setIssuesOpen(false)}>
                <X />
              </Button>
            </div>
          </motion.div>
        )}
      </AnimatePresence>
      <div className="flex min-h-0 flex-1">
        <aside className="scrollbar-thin hidden w-60 shrink-0 overflow-y-auto border-r border-border bg-surface p-3 md:block" aria-label="Steps">
          <StepPalette onAdd={(k) => addNode(k)} />
        </aside>
        <div
          className="chat-wall relative min-w-0 flex-1"
          onDragOver={(e) => {
            e.preventDefault()
            e.dataTransfer.dropEffect = "move"
          }}
          onDrop={(e) => {
            e.preventDefault()
            const kind = e.dataTransfer.getData("application/oc-node")
            if (kind in NODE_SPECS && kind !== "start") addNode(kind as BotNodeKind, rf.screenToFlowPosition({ x: e.clientX, y: e.clientY }))
          }}
        >
          <ReactFlow<FlowNode, Edge>
            nodes={nodes}
            edges={edges}
            nodeTypes={nodeTypes}
            onNodesChange={(c) => {
              // The Start node is created with deletable: false, so it can't be removed.
              onNodesChange(c)
              if (Array.from(c).some((x) => x.type !== "select" && x.type !== "dimensions")) setDirty(true)
            }}
            onEdgesChange={(c) => {
              onEdgesChange(c)
              if (Array.from(c).some((x) => x.type === "remove")) setDirty(true)
            }}
            onConnect={onConnect}
            onSelectionChange={({ nodes: sel }) => setSelectedId(sel.length === 1 ? sel[0].id : null)}
            onPaneClick={() => setSelectedId(null)}
            deleteKeyCode={["Delete", "Backspace"]}
            fitView
            fitViewOptions={{ padding: 0.3, maxZoom: 1 }}
            proOptions={{ hideAttribution: true }}
          >
            <Background variant={BackgroundVariant.Dots} gap={20} size={1.2} />
            <Controls position="bottom-left" className="pointer-coarse:[&_button]:!size-10" />
            <MiniMap pannable zoomable className="!hidden lg:!block" nodeColor="var(--primary)" maskColor="color-mix(in oklab, var(--bg) 70%, transparent)" />
          </ReactFlow>
        </div>
        <AnimatePresence initial={false}>
          {selected && isDesktop && (
            <motion.aside
              key="inspector"
              initial={{ width: 0, opacity: 0 }}
              animate={{ width: 340, opacity: 1 }}
              exit={{ width: 0, opacity: 0 }}
              transition={{ type: "spring", stiffness: 360, damping: 36 }}
              className={cn("scrollbar-thin shrink-0 overflow-y-auto overflow-x-hidden border-l border-border bg-surface")}
            >
              <div className="w-[340px]">{inspector}</div>
            </motion.aside>
          )}
        </AnimatePresence>
      </div>
      {!isDesktop && (
        <>
          <Sheet open={paletteOpen} onClose={() => setPaletteOpen(false)} side="left" title="Add a step" className="w-[min(320px,88vw)]">
            <div className="p-3">
              <StepPalette
                onAdd={(k) => {
                  addNode(k)
                  setPaletteOpen(false)
                }}
              />
            </div>
          </Sheet>
          <Sheet open={!!selected} onClose={() => setSelectedId(null)} title="Edit step">
            {inspector ?? <span />}
          </Sheet>
        </>
      )}
      <SettingsDialog
        key={`${flow.id}-${settingsOpen}`}
        flow={flow}
        open={settingsOpen}
        onClose={() => setSettingsOpen(false)}
        onSaved={(f) => {
          setFlow((cur) => ({ ...cur, trigger_keywords: f.trigger_keywords, trigger_match: f.trigger_match, description: f.description }))
          qc.invalidateQueries({ queryKey: ["bot-flows"] })
        }}
      />
    </div>
  )
}

export function BuilderView() {
  const id = useSearchParams().get("id") ?? ""
  const q = useQuery({ queryKey: ["bot-flows", id], queryFn: () => botApi.get(id), enabled: !!id, staleTime: Infinity })
  if (!id) return <ErrorState error={new Error("No chatbot selected. Open one from the chatbots list.")} />
  if (q.isLoading)
    return (
      <div className="flex flex-1 flex-col gap-3 p-6">
        <Skeleton className="h-10 w-72" />
        <Skeleton className="flex-1" />
      </div>
    )
  if (q.error) return <ErrorState error={q.error} onRetry={() => q.refetch()} />
  return (
    <ReactFlowProvider>
      <Canvas key={q.data!.id} flow={q.data!} />
    </ReactFlowProvider>
  )
}
