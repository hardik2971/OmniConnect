"use client"

import { useState } from "react"
import Link from "next/link"
import { useQuery } from "@tanstack/react-query"
import { Trash2 } from "lucide-react"
import { dealsApi } from "@/api/crm.api"
import { usersApi } from "@/api/settings.api"
import { Button } from "@/components/ui/button"
import { Dialog } from "@/components/ui/dialog"
import { Field, Input, Select, Textarea } from "@/components/ui/input"
import { confirm } from "@/components/shared/confirm"
import { ContactPicker } from "@/components/crm/crm-shared"
import { useMutate } from "@/hooks/use-mutate"
import { ApiError, errorMessage } from "@/lib/http"
import { formatDate, timeAgo } from "@/lib/utils"
import type { Deal, DealBody, DealPriority, PipelineStage } from "@/types/crm"
import { useT } from "@/lib/i18n"

/** Every list that shows deals or their totals. */
export const DEAL_KEYS = [["pipeline-board"], ["pipeline-stats"], ["deals"], ["pipelines"], ["contact-activity"]]

/** Create or edit a deal. Mount it with a `key` so it starts from fresh values. */
export function DealDialog({
  deal,
  stages,
  stageId,
  contact: initialContact = null,
  currency,
  onClose,
}: {
  deal?: Deal | null
  stages: PipelineStage[]
  stageId?: string
  contact?: { id: string; name: string } | null
  currency: string
  onClose: () => void
}) {
  const firstOpen = stages.find((s) => s.type === "open")?.id ?? stages[0]?.id ?? ""
  const [title, setTitle] = useState(deal?.title ?? "")
  const [stage, setStage] = useState(deal?.stage_id ?? stageId ?? firstOpen)
  const [value, setValue] = useState(deal ? String(deal.value) : "")
  const [priority, setPriority] = useState<DealPriority>(deal?.priority ?? "medium")
  const [owner, setOwner] = useState(deal?.owner_id ?? "")
  const [contact, setContact] = useState(deal?.contact_id ? { id: deal.contact_id, name: deal.contact_name ?? "Contact" } : initialContact)
  const [closeDate, setCloseDate] = useState(deal?.expected_close_date ?? "")
  const [description, setDescription] = useState(deal?.description ?? "")
  const [errors, setErrors] = useState<Record<string, string>>({})
  const t = useT()
  const users = useQuery({ queryKey: ["users", "names"], queryFn: usersApi.names })

  const save = useMutate((b: DealBody) => (deal ? dealsApi.update(deal.id, b) : dealsApi.create(b)), {
    success: deal ? "Deal saved" : "Deal created",
    invalidate: DEAL_KEYS,
    onSuccess: onClose,
    silent: true,
  })
  const remove = useMutate(() => dealsApi.remove(deal!.id), { success: "Deal deleted", invalidate: DEAL_KEYS, onSuccess: onClose })

  const submit = () => {
    if (!title.trim()) return setErrors({ title: "Title is required" })
    setErrors({})
    save.mutate(
      {
        title: title.trim(),
        stage_id: stage,
        value: value === "" ? 0 : Number(value),
        priority,
        owner_id: owner || null,
        contact_id: contact?.id ?? null,
        expected_close_date: closeDate || null,
        description: description.trim() || null,
      },
      {
        onError: (e) =>
          setErrors(e instanceof ApiError && e.errors ? Object.fromEntries(Object.entries(e.errors).map(([k, v]) => [k, v[0]])) : { form: errorMessage(e) }),
      },
    )
  }

  return (
    <Dialog
      open
      onClose={onClose}
      title={deal ? "Edit deal" : "New deal"}
      description={deal ? `${t("Added {date}", { date: formatDate(deal.created_at) })}${deal.stage_changed_at ? `, ${t("in this stage since {time}", { time: timeAgo(deal.stage_changed_at) })}` : ""}` : undefined}
      size="lg"
      footer={
        <>
          {deal && (
            <Button
              variant="ghost"
              className="mr-auto text-danger hover:bg-danger-soft hover:text-danger"
              onClick={async () => {
                if (await confirm({ title: t("Delete “{name}”?", { name: deal.title }), danger: true, confirmLabel: "Delete" })) remove.mutate(undefined)
              }}
            >
              <Trash2 /> Delete
            </Button>
          )}
          <Button variant="ghost" onClick={onClose}>
            Cancel
          </Button>
          <Button onClick={submit} loading={save.isPending}>
            {deal ? "Save" : "Create deal"}
          </Button>
        </>
      }
    >
      <form
        className="grid grid-cols-1 gap-4 sm:grid-cols-2"
        onSubmit={(e) => {
          e.preventDefault()
          submit()
        }}
      >
        {errors.form && (
          <p role="alert" className="rounded-lg bg-danger-soft px-3 py-2 text-sm text-danger sm:col-span-2">
            {t(errors.form)}
          </p>
        )}
        <Field label="Title" required htmlFor="deal-title" error={errors.title} className="sm:col-span-2">
          <Input id="deal-title" value={title} maxLength={255} onChange={(e) => setTitle(e.target.value)} placeholder="Annual subscription for Asha Stores" autoFocus />
        </Field>
        <Field label="Contact" htmlFor="deal-contact" error={errors.contact_id} className="sm:col-span-2">
          <ContactPicker id="deal-contact" value={contact} onChange={setContact} />
          {deal?.contact_id && contact?.id === deal.contact_id && (
            <Link href={`/contacts/details?id=${deal.contact_id}`} className="self-start text-xs font-medium text-primary hover:underline">
              {t("Open contact")}
            </Link>
          )}
        </Field>
        <Field label={t("Value ({currency})", { currency })} htmlFor="deal-value" error={errors.value}>
          <Input id="deal-value" type="number" min={0} step="0.01" inputMode="decimal" value={value} onChange={(e) => setValue(e.target.value)} placeholder="0" />
        </Field>
        <Field label="Stage" htmlFor="deal-stage" error={errors.stage_id}>
          <Select id="deal-stage" value={stage} onChange={(e) => setStage(e.target.value)}>
            {stages.map((s) => (
              <option key={s.id} value={s.id}>
                {s.name}
              </option>
            ))}
          </Select>
        </Field>
        <Field label="Owner" htmlFor="deal-owner" error={errors.owner_id}>
          <Select id="deal-owner" value={owner} onChange={(e) => setOwner(e.target.value)}>
            <option value="">Unassigned</option>
            {owner && !users.data?.some((u) => u.id === owner) && <option value={owner}>{deal?.owner_name ?? "Former member"}</option>}
            {users.data?.map((u) => (
              <option key={u.id} value={u.id}>
                {u.name}
              </option>
            ))}
          </Select>
        </Field>
        <Field label="Priority" htmlFor="deal-priority">
          <Select id="deal-priority" value={priority} onChange={(e) => setPriority(e.target.value as DealPriority)}>
            <option value="low">Low</option>
            <option value="medium">Medium</option>
            <option value="high">High</option>
          </Select>
        </Field>
        <Field label="Expected close date" htmlFor="deal-close" error={errors.expected_close_date}>
          <Input id="deal-close" type="date" value={closeDate} onChange={(e) => setCloseDate(e.target.value)} />
        </Field>
        <Field label="Description" htmlFor="deal-description" error={errors.description} className="sm:col-span-2">
          <Textarea id="deal-description" value={description} onChange={(e) => setDescription(e.target.value)} />
        </Field>
        <button type="submit" hidden />
      </form>
    </Dialog>
  )
}
