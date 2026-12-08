"use client"

import { useEffect, useState } from "react"
import { useQuery } from "@tanstack/react-query"
import { AnimatePresence, motion } from "framer-motion"
import { Clock, MessageSquareText, Pencil, Plus, Trash2 } from "lucide-react"
import { dripsApi, sequencesApi } from "@/api/automations.api"
import { messageTemplatesApi } from "@/api/templates.api"
import { Button } from "@/components/ui/button"
import { Dialog } from "@/components/ui/dialog"
import { Field, Input, Select, Textarea } from "@/components/ui/input"
import { StatusBadge } from "@/components/ui/badge"
import { CrudSection } from "@/components/shared/crud-page"
import { PageHeader } from "@/components/shared/page-header"
import { AutomationsNav } from "@/components/automations/automations-nav"
import { useMutate } from "@/hooks/use-mutate"
import { formatNumber, timeAgo } from "@/lib/utils"
import type { Drip, DripStep } from "@/types/models"

type Kind = "drip" | "sequence"
const API = { drip: dripsApi, sequence: sequencesApi }
const COPY = {
  drip: {
    title: "Drips",
    entity: "Drip",
    description: "A timed series of template messages. Enrol an audience from a campaign and each step goes out on schedule.",
    stepHint: "Drips run outside the 24-hour window, so every step must be an approved template.",
  },
  sequence: {
    title: "Sequences",
    entity: "Sequence",
    description: "Follow-ups that start when a contact enters a conversation flow, such as after a purchase or a chatbot hand-off.",
    stepHint: "Free-text steps only send while the 24-hour window is open; use a template for anything later.",
  },
}

function StepsEditor({ kind, open, item, onClose }: { kind: Kind; open: boolean; item: Drip | null; onClose: () => void }) {
  const api = API[kind]
  const [name, setName] = useState("")
  const [description, setDescription] = useState("")
  const [steps, setSteps] = useState<DripStep[]>([])
  const templates = useQuery({ queryKey: ["templates", "names"], queryFn: messageTemplatesApi.names, enabled: open })
  const full = useQuery({ queryKey: [kind, item?.id], queryFn: () => api.get(item!.id), enabled: open && !!item })

  useEffect(() => {
    if (!open) return
    const src = full.data ?? item
    // Reset the editor whenever it opens or the full record arrives.
    // eslint-disable-next-line react-hooks/set-state-in-effect
    setName(src?.name ?? "")
    setDescription(src?.description ?? "")
    setSteps(src?.steps?.length ? src.steps : [{ delay_value: 0, delay_unit: "minutes", message_template_id: "" }])
  }, [open, item, full.data])

  const save = useMutate(
    () => {
      const body = { name, description, steps } as Partial<Drip>
      return item ? api.update(item.id, body) : api.create(body)
    },
    { success: `${COPY[kind].entity} saved`, invalidate: [[kind]], onSuccess: onClose },
  )
  const set = (i: number, p: Partial<DripStep>) => setSteps((s) => s.map((x, j) => (j === i ? { ...x, ...p } : x)))

  return (
    <Dialog
      open={open}
      onClose={onClose}
      size="lg"
      title={item ? `Edit ${COPY[kind].entity.toLowerCase()}` : `New ${COPY[kind].entity.toLowerCase()}`}
      description={COPY[kind].stepHint}
      footer={
        <>
          <Button variant="ghost" onClick={onClose}>
            Cancel
          </Button>
          <Button loading={save.isPending} disabled={!name.trim() || !steps.length} onClick={() => save.mutate(undefined)}>
            Save
          </Button>
        </>
      }
    >
      <div className="space-y-4">
        <div className="grid gap-4 sm:grid-cols-2">
          <Field label="Name" required>
            <Input value={name} onChange={(e) => setName(e.target.value)} placeholder="New customer onboarding" />
          </Field>
          <Field label="Description">
            <Input value={description} onChange={(e) => setDescription(e.target.value)} />
          </Field>
        </div>
        <ol className="relative space-y-3 pl-8">
          <span className="absolute bottom-4 left-[13px] top-4 w-px bg-border" aria-hidden />
          <AnimatePresence initial={false}>
            {steps.map((s, i) => (
              <motion.li key={i} layout initial={{ opacity: 0, y: -8 }} animate={{ opacity: 1, y: 0 }} exit={{ opacity: 0, x: 20 }} className="relative">
                <span className="absolute -left-8 top-3 flex size-7 items-center justify-center rounded-full bg-lagoon text-xs font-semibold text-white">{i + 1}</span>
                <div className="space-y-2 rounded-xl border border-border bg-surface p-3">
                  <div className="flex flex-wrap items-center gap-2 text-sm">
                    <Clock className="size-4 text-muted" />
                    {i === 0 ? "Send" : "Then wait"}
                    <Input type="number" min={0} className="h-9 w-20" aria-label="Delay" value={s.delay_value} onChange={(e) => set(i, { delay_value: Number(e.target.value) })} />
                    <Select className="h-9 w-28" aria-label="Delay unit" value={s.delay_unit} onChange={(e) => set(i, { delay_unit: e.target.value as DripStep["delay_unit"] })}>
                      <option value="minutes">minutes</option>
                      <option value="hours">hours</option>
                      <option value="days">days</option>
                    </Select>
                    {i === 0 ? "after enrolment" : "and send"}
                    <Button variant="ghost" size="icon-sm" className="ml-auto" aria-label="Remove step" onClick={() => setSteps(steps.filter((_, j) => j !== i))}>
                      <Trash2 />
                    </Button>
                  </div>
                  <Select aria-label="Template" value={s.message_template_id ?? ""} onChange={(e) => set(i, { message_template_id: e.target.value || null })}>
                    <option value="">{kind === "sequence" ? "Free-text message (below)" : "Choose an approved template"}</option>
                    {templates.data?.map((t) => (
                      <option key={t.id} value={t.id}>
                        {t.name} ({t.language})
                      </option>
                    ))}
                  </Select>
                  {kind === "sequence" && !s.message_template_id && (
                    <Textarea aria-label="Message" className="min-h-[64px]" value={s.message ?? ""} onChange={(e) => set(i, { message: e.target.value })} placeholder="How is everything going with your order?" />
                  )}
                </div>
              </motion.li>
            ))}
          </AnimatePresence>
        </ol>
        <Button variant="outline" size="sm" onClick={() => setSteps([...steps, { delay_value: 1, delay_unit: "days", message_template_id: "" }])}>
          <Plus /> Add step
        </Button>
      </div>
    </Dialog>
  )
}

export function DripView({ kind }: { kind: Kind }) {
  const api = API[kind]
  const c = COPY[kind]
  const [dialog, setDialog] = useState<{ open: boolean; item: Drip | null }>({ open: false, item: null })
  return (
    <>
      <PageHeader
        title={c.title}
        description={c.description}
        actions={
          <Button onClick={() => setDialog({ open: true, item: null })}>
            <Plus /> New {c.entity.toLowerCase()}
          </Button>
        }
      >
        <AutomationsNav />
      </PageHeader>
      <CrudSection<Drip>
        queryKey={[kind]}
        api={{ list: api.list, remove: api.remove }}
        entity={c.entity}
        onRowClick={(r) => setDialog({ open: true, item: r })}
        rowActions={(r) => [{ label: "Edit steps", icon: <Pencil />, onSelect: () => setDialog({ open: true, item: r }) }]}
        columns={[
          {
            key: "name",
            header: c.entity,
            cell: (r) => (
              <span>
                <span className="block font-medium">{r.name}</span>
                {r.description && <span className="block max-w-md truncate text-xs text-muted">{r.description}</span>}
              </span>
            ),
          },
          {
            key: "steps",
            header: "Steps",
            cell: (r) => (
              <span className="inline-flex items-center gap-1.5 text-muted">
                <MessageSquareText className="size-3.5" /> {r.steps?.length ?? 0}
              </span>
            ),
          },
          { key: "enrolled", header: "Enrolled", hideOnMobile: true, cell: (r) => <span className="tabular-nums">{formatNumber(r.enrolled_count)}</span> },
          { key: "status", header: "Status", hideOnMobile: true, cell: (r) => <StatusBadge status={r.status ?? (r.is_active === false ? "inactive" : "active")} /> },
          { key: "created_at", header: "Created", hideOnMobile: true, cell: (r) => <span className="text-muted">{timeAgo(r.created_at)}</span> },
        ]}
      />
      <StepsEditor kind={kind} open={dialog.open} item={dialog.item} onClose={() => setDialog({ open: false, item: null })} />
    </>
  )
}
