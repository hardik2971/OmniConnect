"use client"

import { useCallback, useEffect, useMemo, useState, useSyncExternalStore } from "react"
import Link from "next/link"
import { useSearchParams } from "next/navigation"
import { useQuery, useQueryClient } from "@tanstack/react-query"
import {
  addEdge, Background, BackgroundVariant, Controls, MiniMap, ReactFlow, ReactFlowProvider, useEdgesState, useNodesState, useReactFlow,
  MarkerType, type Connection, type Edge,
} from "@xyflow/react"
import "@xyflow/react/dist/style.css"
import { AnimatePresence, motion } from "framer-motion"
import { ArrowLeft, Download, Plus, Save } from "lucide-react"
import { toast } from "sonner"
import { botApi } from "@/api/automations.api"
import { Button } from "@/components/ui/button"
import { Switch } from "@/components/ui/switch"
import { Skeleton } from "@/components/ui/skeleton"
import { Sheet } from "@/components/ui/dialog"
import { ErrorState } from "@/components/shared/states"
import { BotNode, type FlowNode } from "@/components/bot-builder/bot-node"
import { Inspector } from "@/components/bot-builder/inspector"
import { NODE_SPECS, PALETTE_GROUPS, type BotNodeKind } from "@/components/bot-builder/node-types"
import { errorMessage } from "@/lib/http"
import { cn, downloadBlob, uid } from "@/lib/utils"
import type { BotEdge, BotFlow, BotNode as ApiNode } from "@/types/models"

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
      <p className="mb-2 px-1 text-[13px] text-muted">Drag a step onto the canvas or click to add it.</p>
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
                <s.icon className="size-4 text-primary" />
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
const edgeDefaults = { type: "smoothstep", animated: true, markerEnd: { type: MarkerType.ArrowClosed } }

function toFlow(flow: BotFlow): { nodes: FlowNode[]; edges: Edge[] } {
  const nodes: FlowNode[] = (flow.nodes ?? []).map((n) => ({
    id: n.id,
    type: (n.type in NODE_SPECS ? n.type : "message") as BotNodeKind,
    position: n.position ?? { x: 0, y: 0 },
    data: n.data ?? {},
  }))
  if (!nodes.some((n) => n.type === "start")) nodes.unshift({ id: "start", type: "start", position: { x: 40, y: 160 }, data: {} })
  const edges: Edge[] = (flow.edges ?? []).map((e) => ({ ...e, ...edgeDefaults, sourceHandle: e.sourceHandle ?? undefined, targetHandle: e.targetHandle ?? undefined }))
  return { nodes, edges }
}

function Canvas({ flow }: { flow: BotFlow }) {
  const qc = useQueryClient()
  const initial = useMemo(() => toFlow(flow), [flow])
  const [nodes, setNodes, onNodesChange] = useNodesState<FlowNode>(initial.nodes)
  const [edges, setEdges, onEdgesChange] = useEdgesState<Edge>(initial.edges)
  const [selectedId, setSelectedId] = useState<string | null>(null)
  const [active, setActive] = useState(!!flow.is_active)
  const [name, setName] = useState(flow.name)
  const [saving, setSaving] = useState(false)
  const [dirty, setDirty] = useState(false)
  const rf = useReactFlow()
  const selected = nodes.find((n) => n.id === selectedId) ?? null
  const isDesktop = useIsDesktop()
  const [paletteOpen, setPaletteOpen] = useState(false)

  const onConnect = useCallback(
    (c: Connection) => {
      setEdges((eds) => addEdge({ ...c, id: `e-${uid()}`, ...edgeDefaults }, eds.filter((e) => !(e.source === c.source && e.sourceHandle === c.sourceHandle))))
      setDirty(true)
    },
    [setEdges],
  )

  const addNode = (kind: BotNodeKind, position?: { x: number; y: number }) => {
    const id = `${kind}-${uid().slice(0, 8)}`
    const pos = position ?? rf.screenToFlowPosition({ x: window.innerWidth / 2, y: window.innerHeight / 2 })
    setNodes((ns) => [...ns.map((n) => ({ ...n, selected: false })), { id, type: kind, position: pos, data: { ...NODE_SPECS[kind].defaults }, selected: true }])
    setSelectedId(id)
    setDirty(true)
  }

  const save = useCallback(async () => {
    setSaving(true)
    try {
      const payload = {
        name,
        nodes: nodes.map<ApiNode>((n) => ({ id: n.id, type: n.type, position: n.position, data: n.data })),
        edges: edges.map<BotEdge>((e) => ({ id: e.id, source: e.source, target: e.target, sourceHandle: e.sourceHandle ?? null, targetHandle: e.targetHandle ?? null })),
      }
      await botApi.save(flow.id, payload)
      setDirty(false)
      qc.invalidateQueries({ queryKey: ["bot-flows"] })
      toast.success("Chatbot saved")
    } catch (e) {
      toast.error(errorMessage(e))
    } finally {
      setSaving(false)
    }
  }, [edges, nodes, name, flow.id, qc])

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
    setActive(v)
    try {
      await botApi.update(flow.id, { is_active: v })
      toast.success(v ? "Chatbot is live" : "Chatbot turned off")
      qc.invalidateQueries({ queryKey: ["bot-flows"] })
    } catch (e) {
      setActive(!v)
      toast.error(errorMessage(e))
    }
  }

  const inspector = selected ? (
    <Inspector
      flowId={flow.id}
      node={selected}
      onChange={(data) => {
        setNodes((ns) => ns.map((n) => (n.id === selected.id ? { ...n, data } : n)))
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

  const unlinked = nodes.filter((n) => n.type !== "start" && !edges.some((e) => e.target === n.id)).length

  return (
    <div className="flex h-[calc(100dvh-4rem)] min-h-0 flex-col">
      <div className="flex flex-wrap items-center gap-3 border-b border-border bg-surface px-4 py-2.5">
        <Link href="/automations/chatbots" className="rounded-md p-1.5 text-muted hover:bg-surface-2 hover:text-fg pointer-coarse:p-3" aria-label="Back to chatbots">
          <ArrowLeft className="size-4" />
        </Link>
        <input
          value={name}
          onChange={(e) => {
            setName(e.target.value)
            setDirty(true)
          }}
          aria-label="Chatbot name"
          className="min-w-0 flex-1 basis-40 rounded-md bg-transparent px-1.5 py-1 font-display text-lg font-semibold outline-none hover:bg-surface-2 focus:bg-surface-2"
        />
        {unlinked > 0 && <span className="hidden text-xs text-warning md:inline">{unlinked} step{unlinked > 1 ? "s" : ""} not connected</span>}
        <Button variant="outline" size="sm" className="md:hidden" onClick={() => setPaletteOpen(true)}>
          <Plus /> Add step
        </Button>
        <label className="flex items-center gap-2 text-sm">
          <Switch checked={active} onCheckedChange={toggleActive} label="Chatbot live" /> {active ? "Live" : "Off"}
        </label>
        <Button
          variant="ghost"
          size="icon-sm"
          aria-label="Export as JSON"
          onClick={() => downloadBlob(new Blob([JSON.stringify({ name, nodes, edges }, null, 2)], { type: "application/json" }), `${name || "chatbot"}.json`)}
        >
          <Download />
        </Button>
        <Button onClick={save} loading={saving} variant={dirty ? "primary" : "outline"}>
          <Save /> {dirty ? "Save changes" : "Saved"}
        </Button>
      </div>
      <div className="flex min-h-0 flex-1">
        <aside className="scrollbar-thin hidden w-56 shrink-0 overflow-y-auto border-r border-border bg-surface p-3 md:block" aria-label="Steps">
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
            const kind = e.dataTransfer.getData("application/oc-node") as BotNodeKind
            if (kind) addNode(kind, rf.screenToFlowPosition({ x: e.clientX, y: e.clientY }))
          }}
        >
          <ReactFlow<FlowNode, Edge>
            nodes={nodes}
            edges={edges}
            nodeTypes={nodeTypes}
            onNodesChange={(c) => {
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
              animate={{ width: 320, opacity: 1 }}
              exit={{ width: 0, opacity: 0 }}
              transition={{ type: "spring", stiffness: 360, damping: 36 }}
              className={cn("scrollbar-thin shrink-0 overflow-y-auto overflow-x-hidden border-l border-border bg-surface")}
            >
              <div className="w-[320px]">
                {inspector}
              </div>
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
            {inspector}
          </Sheet>
        </>
      )}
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
