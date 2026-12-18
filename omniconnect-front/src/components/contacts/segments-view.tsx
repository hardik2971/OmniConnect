"use client"

import { useEffect, useState } from "react"
import { useRouter } from "next/navigation"
import { useQuery } from "@tanstack/react-query"
import { AnimatePresence, motion } from "framer-motion"
import { Eye, Megaphone, Plus, Trash2, Users, X } from "lucide-react"
import { toast } from "sonner"
import { attributeKeysApi, segmentsApi, tagsApi } from "@/api/contacts.api"
import { Button } from "@/components/ui/button"
import { Dialog, Sheet } from "@/components/ui/dialog"
import { Field, Input, Select } from "@/components/ui/input"
import { Tabs } from "@/components/ui/tabs"
import { Avatar } from "@/components/ui/avatar"
import { SkeletonRows } from "@/components/ui/skeleton"
import { CrudSection } from "@/components/shared/crud-page"
import { PageHeader } from "@/components/shared/page-header"
import { EmptyState, ErrorState } from "@/components/shared/states"
import { AnimatedCounter } from "@/components/shared/animated-counter"
import { ContactsNav } from "@/components/contacts/contacts-nav"
import { useMutate } from "@/hooks/use-mutate"
import { errorMessage } from "@/lib/http"
import { contactPhone } from "@/lib/phone"
import { formatNumber, timeAgo } from "@/lib/utils"
import type { Segment } from "@/types/models"
import { T, useT } from "@/lib/i18n"

interface Condition {
  field: string
  operator: string
  value: string
}
interface Rules {
  match: "all" | "any"
  conditions: Condition[]
}

const OPERATORS: Record<string, { value: string; label: string }[]> = {
  text: [
    { value: "equals", label: "is" },
    { value: "not_equals", label: "is not" },
    { value: "contains", label: "contains" },
    { value: "is_set", label: "has any value" },
    { value: "is_not_set", label: "has no value" },
  ],
  tag: [
    { value: "has", label: "has tag" },
    { value: "not_has", label: "doesn't have tag" },
  ],
  date: [
    { value: "after", label: "after" },
    { value: "before", label: "before" },
  ],
  bool: [{ value: "equals", label: "is" }],
}

function kindOf(field: string) {
  if (field === "tag") return "tag"
  if (field === "created_at" || field === "last_message_at") return "date"
  if (field === "allow_campaign") return "bool"
  return "text"
}

/** The API stores `{match, filters:[{field, operator, value, key?}]}`; the builder edits `conditions`. */
function parseRules(r: unknown): Rules {
  const v = r as { match?: string; conditions?: unknown; filters?: unknown } | null
  const rows = Array.isArray(v?.conditions) ? v.conditions : Array.isArray(v?.filters) ? v.filters : []
  const conditions = (rows as Record<string, unknown>[]).map((row) => {
    let field = String(row.field ?? "")
    if ((field === "attribute" || field === "attributes") && row.key) field = `attribute:${String(row.key)}`
    else field = field.replace(/^attributes?\./, "attribute:")
    if (field === "tags") field = "tag"
    const kind = kindOf(field)
    let operator = String(row.operator ?? "equals")
    if (kind === "tag") operator = ["not_has", "has_none", "not_in", "not_equals"].includes(operator) ? "not_has" : "has"
    else if (operator === "is_not_empty") operator = "is_set"
    else if (operator === "is_empty") operator = "is_not_set"
    const raw = Array.isArray(row.value) ? row.value[0] : row.value
    return { field, operator, value: raw === undefined || raw === null ? "" : String(raw) }
  })
  return { match: v?.match === "any" ? "any" : "all", conditions }
}

const isValueless = (op: string) => op === "is_set" || op === "is_not_set"

function SegmentDialog({ open, onClose, segment }: { open: boolean; onClose: () => void; segment: Segment | null }) {
  const [name, setName] = useState("")
  const [description, setDescription] = useState("")
  const [rules, setRules] = useState<Rules>({ match: "all", conditions: [] })
  const [count, setCount] = useState<number | null>(null)
  const [previewing, setPreviewing] = useState(false)
  const t = useT()
  const tags = useQuery({ queryKey: ["tags", "names"], queryFn: tagsApi.names, enabled: open })
  const attrs = useQuery({ queryKey: ["attribute-keys", "names"], queryFn: attributeKeysApi.names, enabled: open })

  useEffect(() => {
    if (!open) return
    // Reset the draft whenever the dialog opens for a (different) segment.
    // eslint-disable-next-line react-hooks/set-state-in-effect
    setName(segment?.name ?? "")
    setDescription(segment?.description ?? "")
    setRules(segment ? parseRules(segment.rules) : { match: "all", conditions: [{ field: "tag", operator: "has", value: "" }] })
    setCount(segment?.contacts_count ?? null)
  }, [open, segment])

  const save = useMutate(
    () => {
      const body = { name, description, rules }
      return segment ? segmentsApi.update(segment.id, body) : segmentsApi.create(body)
    },
    { success: segment ? "Segment saved" : "Segment created", invalidate: [["segments"]], onSuccess: onClose },
  )

  const preview = async () => {
    setPreviewing(true)
    try {
      const r = await segmentsApi.preview({ rules })
      setCount(r.count)
    } catch (e) {
      toast.error(errorMessage(e))
    } finally {
      setPreviewing(false)
    }
  }

  const fieldOptions = [
    { value: "tag", label: "Tag" },
    { value: "source", label: "Source" },
    { value: "allow_campaign", label: "Campaign consent" },
    { value: "created_at", label: "Date added" },
    { value: "last_message_at", label: "Last message" },
    ...(Array.isArray(attrs.data) ? attrs.data : []).map((a) => ({ value: `attribute:${a}`, label: a })),
  ]

  const incomplete = rules.conditions.some((c) => !isValueless(c.operator) && !c.value)

  const setCond = (i: number, patch: Partial<Condition>) =>
    setRules((r) => ({ ...r, conditions: r.conditions.map((c, j) => (j === i ? { ...c, ...patch } : c)) }))

  return (
    <Dialog
      open={open}
      onClose={onClose}
      size="lg"
      title={segment ? "Edit segment" : "New segment"}
      description="Segments update themselves: anyone who matches the rules is included."
      footer={
        <>
          <Button variant="ghost" onClick={onClose}>
            Cancel
          </Button>
          <Button onClick={() => save.mutate(undefined)} loading={save.isPending} disabled={!name.trim() || rules.conditions.length === 0 || incomplete}>
            {segment ? "Save segment" : "Create segment"}
          </Button>
        </>
      }
    >
      <div className="space-y-4">
        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
          <Field label="Name" required>
            <Input value={name} onChange={(e) => setName(e.target.value)} placeholder="VIP customers" />
          </Field>
          <Field label="Description">
            <Input value={description} onChange={(e) => setDescription(e.target.value)} />
          </Field>
        </div>
        <div className="rounded-xl border border-border bg-surface-2/40 p-4">
          <div className="mb-3 flex flex-wrap items-center gap-2 text-sm">
            <T>Include contacts that match</T>
            <Tabs<"all" | "any">
              size="sm"
              value={rules.match}
              onChange={(m) => setRules((r) => ({ ...r, match: m }))}
              items={[
                { value: "all", label: "all rules" },
                { value: "any", label: "any rule" },
              ]}
            />
          </div>
          <ul className="space-y-2">
            <AnimatePresence initial={false}>
              {rules.conditions.map((c, i) => {
                const kind = kindOf(c.field)
                return (
                  <motion.li
                    key={i}
                    layout
                    initial={{ opacity: 0, y: -6 }}
                    animate={{ opacity: 1, y: 0 }}
                    exit={{ opacity: 0, x: 20 }}
                    className="grid grid-cols-1 gap-2 sm:grid-cols-[1fr_1fr_1.2fr_auto]"
                  >
                    <Select
                      aria-label={t("Field")}
                      value={c.field}
                      onChange={(e) => {
                        const k = kindOf(e.target.value)
                        setCond(i, { field: e.target.value, operator: OPERATORS[k][0].value, value: k === "bool" ? "true" : "" })
                      }}
                    >
                      {fieldOptions.map((o) => (
                        <option key={o.value} value={o.value}>
                          {o.label}
                        </option>
                      ))}
                    </Select>
                    <Select aria-label={t("Operator")} value={c.operator} onChange={(e) => setCond(i, { operator: e.target.value })}>
                      {OPERATORS[kind].map((o) => (
                        <option key={o.value} value={o.value}>
                          {o.label}
                        </option>
                      ))}
                    </Select>
                    {kind === "tag" ? (
                      <Select aria-label={t("Tag")} value={c.value} onChange={(e) => setCond(i, { value: e.target.value })}>
                        <option value="">Choose a tag</option>
                        {(Array.isArray(tags.data) ? tags.data : []).map((t) => (
                          <option key={t} value={t}>
                            {t}
                          </option>
                        ))}
                      </Select>
                    ) : kind === "bool" ? (
                      <Select aria-label={t("Value")} value={c.value} onChange={(e) => setCond(i, { value: e.target.value })}>
                        <option value="true">Subscribed</option>
                        <option value="false">Opted out</option>
                      </Select>
                    ) : isValueless(c.operator) ? (
                      <span />
                    ) : (
                      <Input aria-label="Value" type={kind === "date" ? "date" : "text"} value={c.value} onChange={(e) => setCond(i, { value: e.target.value })} />
                    )}
                    <Button
                      variant="ghost"
                      size="icon"
                      aria-label="Remove rule"
                      onClick={() => setRules((r) => ({ ...r, conditions: r.conditions.filter((_, j) => j !== i) }))}
                    >
                      <X />
                    </Button>
                  </motion.li>
                )
              })}
            </AnimatePresence>
          </ul>
          <Button
            variant="ghost"
            size="sm"
            className="mt-2"
            onClick={() => setRules((r) => ({ ...r, conditions: [...r.conditions, { field: "tag", operator: "has", value: "" }] }))}
          >
            <Plus /> Add rule
          </Button>
        </div>
        <div className="flex items-center justify-between rounded-xl bg-primary-soft/50 px-4 py-3">
          <span className="text-sm">
            {incomplete ? (
              t("Fill in every rule to preview who matches.")
            ) : count === null ? (
              t("Preview how many contacts match.")
            ) : (
              <>
                <span className="font-display text-xl font-semibold tabular-nums">
                  <AnimatedCounter key={count} value={count} />
                </span>{" "}
                <T>contacts match</T>
              </>
            )}
          </span>
          <Button variant="outline" size="sm" loading={previewing} onClick={preview} disabled={incomplete}>
            <Eye /> Preview
          </Button>
        </div>
      </div>
    </Dialog>
  )
}

function SegmentContacts({ segment, onClose }: { segment: Segment | null; onClose: () => void }) {
  const q = useQuery({ queryKey: ["segments", segment?.id, "contacts"], queryFn: () => segmentsApi.contacts(segment!.id, { per_page: 100 }), enabled: !!segment })
  const t = useT()
  const remove = useMutate((cid: string) => segmentsApi.removeContact(segment!.id, cid), {
    success: "Removed from segment",
    invalidate: [["segments"]],
  })
  return (
    <Sheet open={!!segment} onClose={onClose} title={segment?.name}>
      {q.isLoading ? (
        <SkeletonRows className="p-5" />
      ) : q.error ? (
        <ErrorState error={q.error} onRetry={() => q.refetch()} />
      ) : !q.data?.items.length ? (
        <EmptyState icon={<Users />} title="No one matches yet" description="Contacts appear here as soon as they meet the rules." />
      ) : (
        <ul className="divide-y divide-border">
          {q.data.items.map((c) => (
            <li key={c.id} className="group flex items-center gap-3 px-5 py-3">
              <Avatar name={c.name} size={34} />
              <span className="min-w-0 flex-1">
                <span className="block truncate text-sm font-medium">{c.name}</span>
                <span className="text-xs text-muted">{contactPhone(c)}</span>
              </span>
              <Button variant="ghost" size="icon-sm" aria-label={t("Remove {name}", { name: c.name })} onClick={() => remove.mutate(c.id)} className="opacity-0 group-hover:opacity-100">
                <Trash2 />
              </Button>
            </li>
          ))}
        </ul>
      )}
    </Sheet>
  )
}

export function SegmentsView() {
  const router = useRouter()
  const [dialog, setDialog] = useState<{ open: boolean; segment: Segment | null }>({ open: false, segment: null })
  const [viewing, setViewing] = useState<Segment | null>(null)
  return (
    <>
      <PageHeader
        title="Segments"
        description="Saved audiences for campaigns, built from tags, attributes and activity."
        actions={
          <Button onClick={() => setDialog({ open: true, segment: null })}>
            <Plus /> New segment
          </Button>
        }
      >
        <ContactsNav />
      </PageHeader>
      <CrudSection<Segment>
        queryKey={["segments"]}
        api={{ list: segmentsApi.list, remove: segmentsApi.remove }}
        entity="Segment"
        onRowClick={setViewing}
        rowActions={(r) => [
          { label: "View contacts", icon: <Users />, onSelect: () => setViewing(r) },
          { label: "Edit rules", icon: <Eye />, onSelect: () => setDialog({ open: true, segment: r }) },
          { label: "Send a campaign", icon: <Megaphone />, onSelect: () => router.push(`/campaigns/new?segment_id=${encodeURIComponent(r.id)}`) },
        ]}
        empty={{ title: "No segments yet", description: "Group contacts by tags or attributes, then target them in a campaign." }}
        columns={[
          {
            key: "name",
            header: "Segment",
            cell: (r) => (
              <span>
                <span className="block font-medium">{r.name}</span>
                {r.description && <span className="block max-w-md truncate text-xs text-muted">{r.description}</span>}
              </span>
            ),
          },
          { key: "contacts_count", header: "Contacts", cell: (r) => <span className="font-display font-semibold tabular-nums">{formatNumber(r.contacts_count)}</span> },
          { key: "created_at", header: "Created", hideOnMobile: true, cell: (r) => <span className="text-muted">{timeAgo(r.created_at)}</span> },
        ]}
      />
      <SegmentDialog open={dialog.open} segment={dialog.segment} onClose={() => setDialog({ open: false, segment: null })} />
      <SegmentContacts segment={viewing} onClose={() => setViewing(null)} />
    </>
  )
}
