"use client"

import { useState } from "react"
import { ArrowDown, ArrowUp, Plus, Star, Trash2 } from "lucide-react"
import { pipelinesApi, type StageBody } from "@/api/crm.api"
import { Badge } from "@/components/ui/badge"
import { Button } from "@/components/ui/button"
import { Dialog } from "@/components/ui/dialog"
import { Field, Input, Select } from "@/components/ui/input"
import { confirm } from "@/components/shared/confirm"
import { TintDot, TintPicker } from "@/components/crm/crm-shared"
import { useMutate } from "@/hooks/use-mutate"
import type { Pipeline, PipelineStage, Tint } from "@/types/crm"
import { useT } from "@/lib/i18n"

const KEYS = [["pipelines"], ["pipeline-board"], ["pipeline-stats"], ["deals"]]

function StageRow({
  stage,
  open,
  onToggle,
  first,
  last,
  onMove,
  others,
  canDelete,
}: {
  stage: PipelineStage
  open: boolean
  onToggle: () => void
  first: boolean
  last: boolean
  onMove: (by: -1 | 1) => void
  others: PipelineStage[]
  canDelete: boolean
}) {
  const [name, setName] = useState(stage.name)
  const [color, setColor] = useState<Tint>(stage.color)
  const [probability, setProbability] = useState(String(stage.probability))
  const [rotting, setRotting] = useState(stage.rotting_days ? String(stage.rotting_days) : "")
  const [moveTo, setMoveTo] = useState("")
  const t = useT()
  const save = useMutate((b: StageBody) => pipelinesApi.updateStage(stage.id, b), { success: "Stage saved", invalidate: KEYS, onSuccess: onToggle })
  const remove = useMutate(() => pipelinesApi.removeStage(stage.id, moveTo || undefined), { success: "Stage deleted", invalidate: KEYS })
  const isOpen = stage.type === "open"

  return (
    <li className="rounded-xl border border-border">
      <div className="flex items-center gap-2 px-3 py-2">
        <TintDot color={stage.color} />
        <button type="button" onClick={onToggle} aria-expanded={open} className="min-w-0 flex-1 truncate py-1 text-left text-sm font-medium hover:text-primary">
          {stage.name}
        </button>
        {isOpen ? <span className="text-xs tabular-nums text-muted">{stage.probability}%</span> : <Badge tone={stage.type === "won" ? "success" : "danger"}>{stage.type === "won" ? t("Won") : t("Lost")}</Badge>}
        <Button variant="ghost" size="icon-sm" aria-label={t("Move {name} up", { name: stage.name })} disabled={first} onClick={() => onMove(-1)}>
          <ArrowUp />
        </Button>
        <Button variant="ghost" size="icon-sm" aria-label={t("Move {name} down", { name: stage.name })} disabled={last} onClick={() => onMove(1)}>
          <ArrowDown />
        </Button>
      </div>
      {open && (
        <div className="space-y-4 border-t border-border p-3">
          <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
            <Field label="Name" htmlFor={`n-${stage.id}`} className="sm:col-span-2">
              <Input id={`n-${stage.id}`} value={name} maxLength={100} onChange={(e) => setName(e.target.value)} />
            </Field>
            <Field label="Colour" className="sm:col-span-2">
              <TintPicker value={color} onChange={setColor} />
            </Field>
            {isOpen && (
              <>
                <Field label="Chance of winning (%)" htmlFor={`p-${stage.id}`} hint="Used for the weighted forecast.">
                  <Input id={`p-${stage.id}`} type="number" min={0} max={100} value={probability} onChange={(e) => setProbability(e.target.value)} />
                </Field>
                <Field label="Flag as stale after (days)" htmlFor={`r-${stage.id}`} hint="Leave empty to never flag deals.">
                  <Input id={`r-${stage.id}`} type="number" min={1} max={365} value={rotting} onChange={(e) => setRotting(e.target.value)} />
                </Field>
              </>
            )}
          </div>
          <div className="flex flex-wrap items-center gap-2">
            {canDelete && (
              <>
                <Select aria-label={t("Move deals to")} value={moveTo} onChange={(e) => setMoveTo(e.target.value)} className="h-8 w-52 text-[13px]">
                  <option value="">Move its deals to…</option>
                  {others.map((s) => (
                    <option key={s.id} value={s.id}>
                      {s.name}
                    </option>
                  ))}
                </Select>
                <Button
                  variant="ghost"
                  size="sm"
                  className="text-danger hover:bg-danger-soft hover:text-danger"
                  loading={remove.isPending}
                  onClick={async () => {
                    if (await confirm({ title: t("Delete the stage “{name}”?", { name: stage.name }), danger: true, confirmLabel: "Delete stage" })) remove.mutate(undefined)
                  }}
                >
                  <Trash2 /> Delete
                </Button>
              </>
            )}
            <Button
              size="sm"
              className="ml-auto"
              loading={save.isPending}
              disabled={!name.trim()}
              onClick={() =>
                save.mutate({
                  name: name.trim(),
                  color,
                  ...(isOpen ? { probability: Number(probability || 0), rotting_days: rotting ? Number(rotting) : null } : {}),
                })
              }
            >
              Save stage
            </Button>
          </div>
        </div>
      )}
    </li>
  )
}

/** Rename, reorder and edit the stages of one pipeline. */
export function PipelineSettings({ pipeline, onClose, onDeleted }: { pipeline: Pipeline; onClose: () => void; onDeleted: () => void }) {
  const [name, setName] = useState(pipeline.name)
  const [openId, setOpenId] = useState<string | null>(null)
  const [newStage, setNewStage] = useState("")
  const t = useT()
  const rename = useMutate((n: string) => pipelinesApi.update(pipeline.id, { name: n }), { success: "Pipeline renamed", invalidate: [["pipelines"]] })
  const makeDefault = useMutate(() => pipelinesApi.update(pipeline.id, { is_default: true }), { success: "Default pipeline changed", invalidate: [["pipelines"]] })
  const remove = useMutate(() => pipelinesApi.remove(pipeline.id), {
    success: "Pipeline deleted",
    invalidate: [["pipelines"]],
    onSuccess: () => {
      onDeleted()
      onClose()
    },
  })
  const add = useMutate((n: string) => pipelinesApi.addStage(pipeline.id, { name: n }), { success: "Stage added", invalidate: KEYS, onSuccess: () => setNewStage("") })
  const order = useMutate((ids: string[]) => pipelinesApi.orderStages(pipeline.id, ids), { invalidate: KEYS })
  const stages = pipeline.stages
  const openStages = stages.filter((s) => s.type === "open")

  const move = (i: number, by: -1 | 1) => {
    const ids = stages.map((s) => s.id)
    ;[ids[i], ids[i + by]] = [ids[i + by], ids[i]]
    order.mutate(ids)
  }

  return (
    <Dialog open onClose={onClose} title="Pipeline settings" description="Stages are shown on the board in this order." size="lg">
      <div className="space-y-5">
        <form
          className="flex items-end gap-2"
          onSubmit={(e) => {
            e.preventDefault()
            if (name.trim()) rename.mutate(name.trim())
          }}
        >
          <Field label="Pipeline name" htmlFor="pipeline-name" className="flex-1">
            <Input id="pipeline-name" value={name} maxLength={100} onChange={(e) => setName(e.target.value)} />
          </Field>
          <Button type="submit" variant="outline" loading={rename.isPending} disabled={!name.trim() || name.trim() === pipeline.name}>
            Rename
          </Button>
        </form>
        <div>
          <p className="mb-2 text-[13px] font-medium">{t("Stages")}</p>
          <ul className="space-y-2">
            {stages.map((s, i) => (
              <StageRow
                key={s.id}
                stage={s}
                open={openId === s.id}
                onToggle={() => setOpenId(openId === s.id ? null : s.id)}
                first={i === 0 || order.isPending}
                last={i === stages.length - 1 || order.isPending}
                onMove={(by) => move(i, by)}
                others={openStages.filter((o) => o.id !== s.id)}
                canDelete={s.type === "open" && openStages.length > 1}
              />
            ))}
          </ul>
          <form
            className="mt-3 flex gap-2"
            onSubmit={(e) => {
              e.preventDefault()
              if (newStage.trim()) add.mutate(newStage.trim())
            }}
          >
            <Input value={newStage} maxLength={100} onChange={(e) => setNewStage(e.target.value)} placeholder="New stage name" aria-label="New stage name" className="h-9" />
            <Button type="submit" size="sm" variant="secondary" className="h-9" loading={add.isPending} disabled={!newStage.trim()}>
              <Plus /> Add stage
            </Button>
          </form>
        </div>
        <div className="flex flex-wrap items-center gap-2 border-t border-border pt-4">
          {pipeline.is_default ? (
            <Badge tone="primary">{t("Default pipeline")}</Badge>
          ) : (
            <>
              <Button variant="outline" size="sm" loading={makeDefault.isPending} onClick={() => makeDefault.mutate(undefined)}>
                <Star /> Make default
              </Button>
              <Button
                variant="ghost"
                size="sm"
                className="ml-auto text-danger hover:bg-danger-soft hover:text-danger"
                onClick={async () => {
                  if (await confirm({ title: t("Delete “{name}”?", { name: pipeline.name }), description: "Only an empty pipeline can be deleted.", danger: true, confirmLabel: "Delete pipeline" }))
                    remove.mutate(undefined)
                }}
              >
                <Trash2 /> Delete pipeline
              </Button>
            </>
          )}
        </div>
      </div>
    </Dialog>
  )
}
