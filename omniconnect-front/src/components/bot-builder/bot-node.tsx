"use client"

import { memo, useContext } from "react"
import { Handle, Position, type NodeProps } from "@xyflow/react"
import { AlertTriangle } from "lucide-react"
import { cn } from "@/lib/utils"
import { useT } from "@/lib/i18n"
import { BuilderContext } from "@/components/bot-builder/builder-context"
import { NODE_SPECS, missingConfig, outputsFor, summary, text } from "@/components/bot-builder/node-types"
import type { FlowNode } from "@/components/bot-builder/graph"

export type { FlowNode } from "@/components/bot-builder/graph"

const TONES = {
  primary: "bg-primary text-primary-fg",
  accent: "bg-accent text-accent-fg",
  info: "bg-info text-white",
  warning: "bg-warning text-white",
  danger: "bg-danger text-white",
  neutral: "bg-surface-2 text-fg",
}

function BotNodeImpl({ id, type, data, selected }: NodeProps<FlowNode>) {
  const t = useT()
  const { visited, startsWith } = useContext(BuilderContext)
  const spec = NODE_SPECS[type]
  const Icon = spec.icon
  const outs = outputsFor(type, data)
  const branched = outs.length > 1 || (outs.length === 1 && outs[0].id !== "next")
  const missing = type === "start" ? null : missingConfig(type, data)
  const title = type === "catalog" ? t(spec.label) : text(data.label) || t(spec.label)
  return (
    <div
      className={cn(
        "w-[240px] rounded-[14px] border bg-surface shadow-lift transition-[box-shadow,border-color]",
        selected ? "border-primary shadow-[0_0_0_3px_color-mix(in_oklab,var(--primary)_25%,transparent)]" : missing ? "border-warning/60" : "border-border",
        visited.has(id) && "border-accent shadow-[0_0_0_3px_color-mix(in_oklab,var(--accent)_30%,transparent)]",
      )}
    >
      {type !== "start" && <Handle type="target" position={Position.Left} className="!size-3 !border-2" />}
      <div className="flex items-center gap-2 border-b border-border px-3 py-2">
        <span className={cn("flex size-6 items-center justify-center rounded-md", TONES[spec.tone])}>
          <Icon className="size-3.5" />
        </span>
        <span className="min-w-0 flex-1 truncate text-[13px] font-semibold">{title}</span>
        {missing && <AlertTriangle className="size-3.5 shrink-0 text-warning" aria-label={t("Needs {what}", { what: missing })} />}
      </div>
      <p className="line-clamp-3 whitespace-pre-line px-3 py-2 text-xs text-muted">{type === "start" ? startsWith : summary(type, data)}</p>
      {branched ? (
        <ul className="space-y-1 px-3 pb-2.5">
          {outs.map((o) => (
            <li key={o.id} className="relative rounded-md bg-surface-2 px-2 py-1 text-[11px] font-medium">
              <span className="block truncate">{o.label}</span>
              <Handle id={o.id} type="source" position={Position.Right} className="!-right-[17px] !size-3 !border-2" />
            </li>
          ))}
        </ul>
      ) : (
        outs.length === 1 && <Handle id="next" type="source" position={Position.Right} className="!size-3 !border-2" />
      )}
    </div>
  )
}

export const BotNode = memo(BotNodeImpl)
