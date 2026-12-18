"use client"

import { useState, type DragEvent } from "react"
import { useQueryClient } from "@tanstack/react-query"
import { AlarmClock, CalendarClock, Flag, MoreHorizontal, Plus, UserRound } from "lucide-react"
import { toast } from "sonner"
import { dealsApi } from "@/api/crm.api"
import { Avatar } from "@/components/ui/avatar"
import { Badge } from "@/components/ui/badge"
import { Button } from "@/components/ui/button"
import { Menu } from "@/components/ui/menu"
import { TintDot, tint } from "@/components/crm/crm-shared"
import { DEAL_KEYS } from "@/components/crm/deal-dialog"
import { errorMessage } from "@/lib/http"
import { cn, formatCurrency, formatDate, formatNumber } from "@/lib/utils"
import type { BoardStage, Deal, PipelineBoard as Board } from "@/types/crm"
import { translate, useT } from "@/lib/i18n"

const day = (d: string) => formatDate(`${d}T12:00:00`)

/** Moves a card between columns in the cached board, keeping counts and totals right. */
function moveCard(board: Board, deal: Deal, stageId: string, index: number): Board {
  return {
    ...board,
    stages: board.stages.map((s) => {
      let { deals, deals_count, total_value } = s
      if (s.id === deal.stage_id) {
        deals = deals.filter((d) => d.id !== deal.id)
        deals_count -= 1
        total_value -= deal.value
      }
      if (s.id === stageId) {
        deals = [...deals.slice(0, index), { ...deal, stage_id: s.id, stage_name: s.name, status: s.type }, ...deals.slice(index)]
        deals_count += 1
        total_value += deal.value
      }
      return { ...s, deals, deals_count, total_value }
    }),
  }
}

function DealCard({
  deal,
  currency,
  stages,
  dragging,
  onOpen,
  onMove,
  onDragStart,
  onDragEnd,
}: {
  deal: Deal
  currency: string
  stages: BoardStage[]
  dragging: boolean
  onOpen: () => void
  onMove: (stageId: string) => void
  onDragStart: (e: DragEvent) => void
  onDragEnd: () => void
}) {
  const t = useT()
  return (
    <article
      draggable
      onDragStart={onDragStart}
      onDragEnd={onDragEnd}
      className={cn(
        "group cursor-grab rounded-xl border border-border bg-surface p-3 shadow-soft transition-[border-color,opacity,box-shadow] hover:border-primary/40 hover:shadow-lift active:cursor-grabbing",
        dragging && "opacity-40",
      )}
    >
      <div className="flex items-start gap-1">
        <button type="button" onClick={onOpen} className="min-w-0 flex-1 text-left text-sm font-medium leading-snug hover:text-primary">
          {deal.title}
        </button>
        <Menu
          portal
          trigger={(p) => (
            <button type="button" aria-label={t("Actions for {name}", { name: deal.title })} {...p} className="-mr-1 -mt-0.5 rounded-md p-1 text-muted hover:bg-surface-2 hover:text-fg pointer-coarse:p-2.5">
              <MoreHorizontal className="size-4" />
            </button>
          )}
          items={stages.filter((s) => s.id !== deal.stage_id).map((s) => ({ label: t("Move to {name}", { name: s.name }), icon: <TintDot color={s.color} />, onSelect: () => onMove(s.id) }))}
        />
      </div>
      <p className="mt-1 font-display text-[15px] font-semibold tabular-nums">{formatCurrency(deal.value, currency)}</p>
      {deal.contact_name && (
        <p className="mt-1 flex items-center gap-1.5 truncate text-xs text-muted">
          <UserRound className="size-3 shrink-0" /> {deal.contact_name}
        </p>
      )}
      {(deal.priority === "high" || deal.is_rotting || deal.expected_close_date) && (
        <div className="mt-2 flex flex-wrap gap-1.5">
          {deal.priority === "high" && (
            <Badge tone="warning">
              <Flag className="size-3" /> {t("High")}
            </Badge>
          )}
          {deal.is_rotting && (
            <Badge tone="danger">
              <AlarmClock className="size-3" /> {t("Stale")}
            </Badge>
          )}
          {deal.expected_close_date && (
            <Badge tone={deal.is_overdue ? "danger" : "neutral"}>
              <CalendarClock className="size-3" /> {day(deal.expected_close_date)}
            </Badge>
          )}
        </div>
      )}
      {deal.owner_name && (
        <div className="mt-2 flex items-center gap-1.5 text-xs text-muted">
          <Avatar name={deal.owner_name} size={18} /> {deal.owner_name}
        </div>
      )}
    </article>
  )
}

export function PipelineBoard({
  board,
  queryKey,
  onOpen,
  onAdd,
}: {
  board: Board
  queryKey: readonly unknown[]
  onOpen: (d: Deal) => void
  onAdd: (stageId: string) => void
}) {
  const qc = useQueryClient()
  const t = useT()
  const [drag, setDrag] = useState<Deal | null>(null)
  const [over, setOver] = useState<{ stage: string; index: number } | null>(null)

  const move = async (deal: Deal, stageId: string, index: number) => {
    await qc.cancelQueries({ queryKey })
    const previous = qc.getQueryData<Board>(queryKey)
    if (previous) qc.setQueryData(queryKey, moveCard(previous, deal, stageId, index))
    try {
      await dealsApi.move(deal.id, stageId, index)
    } catch (e) {
      qc.setQueryData(queryKey, previous)
      toast.error(translate(errorMessage(e)))
    }
    DEAL_KEYS.forEach((k) => qc.invalidateQueries({ queryKey: k }))
  }

  /** Position under the pointer, ignoring the dragged card itself. */
  const indexAt = (e: DragEvent<HTMLElement>) => {
    const cards = Array.from(e.currentTarget.querySelectorAll<HTMLElement>("[data-deal]")).filter((c) => c.dataset.deal !== drag?.id)
    const i = cards.findIndex((c) => {
      const r = c.getBoundingClientRect()
      return e.clientY < r.top + r.height / 2
    })
    return i < 0 ? cards.length : i
  }
  const end = () => {
    setDrag(null)
    setOver(null)
  }

  return (
    <div className="scrollbar-thin -mx-4 flex snap-x gap-3 overflow-x-auto px-4 pb-4 sm:mx-0 sm:px-0">
      {board.stages.map((s) => {
        const target = over?.stage === s.id
        const visible = s.deals.filter((d) => d.id !== drag?.id)
        return (
          <section
            key={s.id}
            aria-label={s.name}
            onDragOver={(e) => {
              if (!drag) return
              e.preventDefault()
              const index = indexAt(e)
              if (over?.stage !== s.id || over.index !== index) setOver({ stage: s.id, index })
            }}
            onDrop={(e) => {
              e.preventDefault()
              if (drag) void move(drag, s.id, indexAt(e))
              end()
            }}
            className={cn("flex w-[280px] shrink-0 snap-start flex-col rounded-[var(--radius-lg)] border bg-surface-2/50 transition-colors", target ? "border-primary/60 bg-primary-soft/40" : "border-border")}
          >
            <header className="rounded-t-[var(--radius-lg)] border-t-[3px] px-3 pb-2 pt-2.5" style={{ borderTopColor: tint(s.color) }}>
              <div className="flex items-center gap-2">
                <h2 className="min-w-0 flex-1 truncate text-sm font-semibold">{s.name}</h2>
                <span className="rounded-full bg-surface px-2 text-xs tabular-nums text-muted">{formatNumber(s.deals_count)}</span>
                <Button variant="ghost" size="icon-sm" aria-label={t("Add a deal to {name}", { name: s.name })} onClick={() => onAdd(s.id)}>
                  <Plus />
                </Button>
              </div>
              <p className="text-xs tabular-nums text-muted">
                {formatCurrency(s.total_value, board.currency)}
                {s.type === "open" && `, ${t("{n}% likely", { n: s.probability })}`}
              </p>
            </header>
            <div className="scrollbar-thin flex max-h-[62dvh] min-h-28 flex-1 flex-col gap-2 overflow-y-auto p-2">
              {s.deals.map((d) => (
                <div key={d.id} data-deal={d.id}>
                  {target && visible[over.index]?.id === d.id && <div className="mb-2 h-0.5 rounded-full bg-primary" />}
                  <DealCard
                    deal={d}
                    currency={board.currency}
                    stages={board.stages}
                    dragging={drag?.id === d.id}
                    onOpen={() => onOpen(d)}
                    onMove={(stageId) => void move(d, stageId, 0)}
                    onDragStart={(e) => {
                      e.dataTransfer.effectAllowed = "move"
                      e.dataTransfer.setData("text/plain", d.id)
                      setDrag(d)
                    }}
                    onDragEnd={end}
                  />
                </div>
              ))}
              {target && over.index >= visible.length && <div className="h-0.5 shrink-0 rounded-full bg-primary" />}
              {s.deals.length === 0 && !target && <p className="py-6 text-center text-xs text-muted">{t("No deals here")}</p>}
              {s.deals_count > s.deals.length && (
                <p className="px-1 py-2 text-center text-xs text-muted">
                  {t("Showing {shown} of {total}. Use the table view to see all.", { shown: s.deals.length, total: formatNumber(s.deals_count) })}
                </p>
              )}
            </div>
          </section>
        )
      })}
    </div>
  )
}
