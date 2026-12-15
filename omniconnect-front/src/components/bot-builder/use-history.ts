"use client"

import { useCallback, useRef, useState } from "react"
import { useReactFlow, type Edge } from "@xyflow/react"
import type { FlowNode } from "@/components/bot-builder/graph"

type Snapshot = { nodes: FlowNode[]; edges: Edge[] }
const MAX = 50
const GROUP_MS = 1000

/** Undo and redo for the canvas. Call `remember` right before a change. */
export function useHistory(apply: (s: Snapshot) => void) {
  const rf = useReactFlow<FlowNode, Edge>()
  const [past, setPast] = useState<Snapshot[]>([])
  const [future, setFuture] = useState<Snapshot[]>([])
  const last = useRef<{ key: string; at: number } | null>(null)

  const current = useCallback((): Snapshot => ({ nodes: rf.getNodes(), edges: rf.getEdges() }), [rf])

  /** Changes with the same `key` in quick succession (typing in one step) undo together. */
  const remember = useCallback(
    (key?: string) => {
      const now = Date.now()
      const grouped = key !== undefined && last.current?.key === key && now - last.current.at < GROUP_MS
      last.current = key === undefined ? null : { key, at: now }
      if (grouped) return
      const snap = current()
      setPast((p) => [...p.slice(1 - MAX), snap])
      setFuture([])
    },
    [current],
  )

  const undo = useCallback(() => {
    const snap = past[past.length - 1]
    if (!snap) return
    last.current = null
    const now = current()
    setFuture((f) => [...f, now])
    setPast((p) => p.slice(0, -1))
    apply(snap)
  }, [past, current, apply])

  const redo = useCallback(() => {
    const snap = future[future.length - 1]
    if (!snap) return
    last.current = null
    const now = current()
    setPast((p) => [...p, now])
    setFuture((f) => f.slice(0, -1))
    apply(snap)
  }, [future, current, apply])

  const forget = useCallback(() => {
    last.current = null
    setPast([])
    setFuture([])
  }, [])

  return { remember, undo, redo, forget, canUndo: past.length > 0, canRedo: future.length > 0 }
}
