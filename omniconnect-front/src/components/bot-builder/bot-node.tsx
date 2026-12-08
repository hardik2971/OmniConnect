"use client"

import { memo } from "react"
import { Handle, Position, type Node, type NodeProps } from "@xyflow/react"
import { cn } from "@/lib/utils"
import { NODE_SPECS, outputsFor, summary, type BotNodeKind } from "@/components/bot-builder/node-types"

export type FlowNode = Node<Record<string, unknown>, BotNodeKind>

const TONES = {
  primary: "bg-primary text-primary-fg",
  accent: "bg-accent text-accent-fg",
  info: "bg-info text-white",
  warning: "bg-warning text-white",
  danger: "bg-danger text-white",
  neutral: "bg-surface-2 text-fg",
}

function BotNodeImpl({ type, data, selected }: NodeProps<FlowNode>) {
  const spec = NODE_SPECS[type]
  const Icon = spec.icon
  const outs = outputsFor(type, data)
  const branched = outs.length > 1
  return (
    <div
      className={cn(
        "w-[240px] rounded-[14px] border bg-surface shadow-lift transition-[box-shadow,border-color]",
        selected ? "border-primary shadow-[0_0_0_3px_color-mix(in_oklab,var(--primary)_25%,transparent)]" : "border-border",
      )}
    >
      {type !== "start" && <Handle type="target" position={Position.Left} className="!size-3 !border-2" />}
      <div className="flex items-center gap-2 border-b border-border px-3 py-2">
        <span className={cn("flex size-6 items-center justify-center rounded-md", TONES[spec.tone])}>
          <Icon className="size-3.5" />
        </span>
        <span className="text-[13px] font-semibold">{spec.label}</span>
      </div>
      <p className="line-clamp-3 px-3 py-2 text-xs text-muted">{summary(type, data)}</p>
      {branched ? (
        <ul className="space-y-1 px-3 pb-2.5">
          {outs.map((o) => (
            <li key={o.id} className="relative rounded-md bg-surface-2 px-2 py-1 text-[11px] font-medium">
              {o.label}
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
