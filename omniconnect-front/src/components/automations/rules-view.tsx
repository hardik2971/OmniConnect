"use client"

import { useEffect, useState } from "react"
import { useQuery } from "@tanstack/react-query"
import { AnimatePresence, motion } from "framer-motion"
import { ArrowDown, Copy, Pencil, Plus, X, Zap } from "lucide-react"
import { rulesApi, botApi } from "@/api/automations.api"
import { messageTemplatesApi } from "@/api/templates.api"
import { tagsApi } from "@/api/contacts.api"
import { usersApi, teamsApi } from "@/api/settings.api"
import { Button } from "@/components/ui/button"
import { Dialog } from "@/components/ui/dialog"
import { Field, Input, Select, Textarea } from "@/components/ui/input"
import { Switch } from "@/components/ui/switch"
import { Badge } from "@/components/ui/badge"
import { ChipInput } from "@/components/shared/chip-input"
import { CrudSection } from "@/components/shared/crud-page"
import { PageHeader } from "@/components/shared/page-header"
import { AutomationsNav } from "@/components/automations/automations-nav"
import { useMutate } from "@/hooks/use-mutate"
import { formatNumber, humanize, timeAgo } from "@/lib/utils"
import type { Rule } from "@/types/models"

const TRIGGERS = [
  { value: "message_received", label: "A customer sends any message" },
  { value: "keyword", label: "A message contains a keyword" },
  { value: "new_contact", label: "A new contact messages for the first time" },
  { value: "conversation_opened", label: "A conversation is reopened" },
  { value: "outside_business_hours", label: "A message arrives outside business hours" },
  { value: "tag_added", label: "A tag is added to a contact" },
  { value: "order_created", label: "A WhatsApp order is placed" },
  { value: "no_reply", label: "An agent hasn't replied in time" },
]

const ACTIONS = [
  { value: "send_text", label: "Send a message" },
  { value: "send_template", label: "Send a template" },
  { value: "assign_agent", label: "Assign to an agent" },
  { value: "assign_team", label: "Assign to a team" },
  { value: "add_tag", label: "Add a tag" },
  { value: "start_chatbot", label: "Start a chatbot" },
  { value: "set_status", label: "Change conversation status" },
]

interface Action {
  type: string
  value: string
}

function triggerOf(r: Rule) {
  return typeof r.trigger === "string" ? r.trigger : r.trigger?.type
}

function RuleDialog({ open, rule, onClose }: { open: boolean; rule: Rule | null; onClose: () => void }) {
  const [name, setName] = useState("")
  const [trigger, setTrigger] = useState("message_received")
  const [keywords, setKeywords] = useState<string[]>([])
  const [minutes, setMinutes] = useState("15")
  const [actions, setActions] = useState<Action[]>([])
  const users = useQuery({ queryKey: ["users", "names"], queryFn: usersApi.names, enabled: open })
  const teams = useQuery({ queryKey: ["teams", "names"], queryFn: teamsApi.names, enabled: open })
  const tags = useQuery({ queryKey: ["tags", "names"], queryFn: tagsApi.names, enabled: open })
  const templates = useQuery({ queryKey: ["templates", "names"], queryFn: messageTemplatesApi.names, enabled: open })
  const bots = useQuery({ queryKey: ["bot-flows", "all"], queryFn: () => botApi.list({ per_page: 100 }), enabled: open })

  useEffect(() => {
    if (!open) return
    const t = rule?.trigger
    // Reset the draft whenever the dialog opens for a different rule.
    // eslint-disable-next-line react-hooks/set-state-in-effect
    setName(rule?.name ?? "")
    setTrigger(triggerOf(rule ?? ({ trigger: "message_received" } as Rule)) ?? "message_received")
    setKeywords(typeof t === "object" && Array.isArray(t.keywords) ? (t.keywords as string[]) : [])
    setMinutes(typeof t === "object" && t.minutes ? String(t.minutes) : "15")
    setActions(Array.isArray(rule?.actions) ? (rule!.actions as Action[]) : [{ type: "send_text", value: "" }])
  }, [open, rule])

  const save = useMutate(
    () => {
      const body = {
        name,
        trigger: { type: trigger, ...(trigger === "keyword" ? { keywords } : {}), ...(trigger === "no_reply" ? { minutes: Number(minutes) } : {}) },
        actions,
        is_active: rule?.is_active ?? true,
      } as Partial<Rule>
      return rule ? rulesApi.update(rule.id, body) : rulesApi.create(body)
    },
    { success: rule ? "Rule saved" : "Rule created", invalidate: [["rules"]], onSuccess: onClose },
  )

  const setAction = (i: number, p: Partial<Action>) => setActions((a) => a.map((x, j) => (j === i ? { ...x, ...p } : x)))

  const valueInput = (a: Action, i: number) => {
    const opts = (list?: { id: string; name: string }[]) =>
      list?.map((o) => (
        <option key={o.id} value={o.id}>
          {o.name}
        </option>
      ))
    switch (a.type) {
      case "send_text":
        return <Textarea aria-label="Message" className="min-h-[70px]" value={a.value} onChange={(e) => setAction(i, { value: e.target.value })} placeholder="Thanks for reaching out! We'll reply shortly." />
      case "send_template":
        return (
          <Select aria-label="Template" value={a.value} onChange={(e) => setAction(i, { value: e.target.value })}>
            <option value="">Choose a template</option>
            {opts(templates.data)}
          </Select>
        )
      case "assign_agent":
        return (
          <Select aria-label="Agent" value={a.value} onChange={(e) => setAction(i, { value: e.target.value })}>
            <option value="round_robin">Next available agent (round robin)</option>
            {opts(users.data)}
          </Select>
        )
      case "assign_team":
        return (
          <Select aria-label="Team" value={a.value} onChange={(e) => setAction(i, { value: e.target.value })}>
            <option value="">Choose a team</option>
            {opts(teams.data)}
          </Select>
        )
      case "add_tag":
        return (
          <Select aria-label="Tag" value={a.value} onChange={(e) => setAction(i, { value: e.target.value })}>
            <option value="">Choose a tag</option>
            {(Array.isArray(tags.data) ? tags.data : []).map((t) => (
              <option key={t} value={t}>
                {t}
              </option>
            ))}
          </Select>
        )
      case "start_chatbot":
        return (
          <Select aria-label="Chatbot" value={a.value} onChange={(e) => setAction(i, { value: e.target.value })}>
            <option value="">Choose a chatbot</option>
            {opts(bots.data?.items)}
          </Select>
        )
      case "set_status":
        return (
          <Select aria-label="Status" value={a.value} onChange={(e) => setAction(i, { value: e.target.value })}>
            <option value="open">Open</option>
            <option value="pending">Pending</option>
            <option value="solved">Solved</option>
          </Select>
        )
      default:
        return <Input value={a.value} onChange={(e) => setAction(i, { value: e.target.value })} />
    }
  }

  return (
    <Dialog
      open={open}
      onClose={onClose}
      size="lg"
      title={rule ? "Edit rule" : "New rule"}
      description="When something happens, OmniConnect does the rest."
      footer={
        <>
          <Button variant="ghost" onClick={onClose}>
            Cancel
          </Button>
          <Button loading={save.isPending} disabled={!name.trim() || !actions.length} onClick={() => save.mutate(undefined)}>
            {rule ? "Save rule" : "Create rule"}
          </Button>
        </>
      }
    >
      <div className="space-y-4">
        <Field label="Rule name" required>
          <Input value={name} onChange={(e) => setName(e.target.value)} placeholder="Welcome new customers" />
        </Field>
        <div className="rounded-xl border border-primary/30 bg-primary-soft/30 p-4">
          <p className="mb-2 flex items-center gap-2 text-sm font-semibold text-primary-strong">
            <Zap className="size-4" /> When
          </p>
          <Select aria-label="Trigger" value={trigger} onChange={(e) => setTrigger(e.target.value)}>
            {TRIGGERS.map((t) => (
              <option key={t.value} value={t.value}>
                {t.label}
              </option>
            ))}
          </Select>
          {trigger === "keyword" && (
            <div className="mt-3">
              <ChipInput value={keywords} onChange={setKeywords} placeholder="price, menu, hours" />
            </div>
          )}
          {trigger === "no_reply" && (
            <Field label="Minutes without a reply" className="mt-3">
              <Input type="number" min={1} value={minutes} onChange={(e) => setMinutes(e.target.value)} />
            </Field>
          )}
        </div>
        <div className="flex justify-center text-muted">
          <ArrowDown className="size-4" />
        </div>
        <div className="rounded-xl border border-accent/30 bg-accent-soft/30 p-4">
          <p className="mb-3 text-sm font-semibold text-accent">Then</p>
          <ul className="space-y-3">
            <AnimatePresence initial={false}>
              {actions.map((a, i) => (
                <motion.li key={i} layout initial={{ opacity: 0, y: -6 }} animate={{ opacity: 1, y: 0 }} exit={{ opacity: 0, x: 20 }} className="space-y-2 rounded-lg bg-surface p-3 shadow-soft">
                  <div className="flex gap-2">
                    <span className="flex size-6 shrink-0 items-center justify-center rounded-full bg-accent text-xs font-semibold text-accent-fg">{i + 1}</span>
                    <Select aria-label="Action" value={a.type} onChange={(e) => setAction(i, { type: e.target.value, value: e.target.value === "assign_agent" ? "round_robin" : "" })} className="h-9">
                      {ACTIONS.map((x) => (
                        <option key={x.value} value={x.value}>
                          {x.label}
                        </option>
                      ))}
                    </Select>
                    <Button variant="ghost" size="icon-sm" aria-label="Remove action" onClick={() => setActions(actions.filter((_, j) => j !== i))}>
                      <X />
                    </Button>
                  </div>
                  {valueInput(a, i)}
                </motion.li>
              ))}
            </AnimatePresence>
          </ul>
          <Button variant="ghost" size="sm" className="mt-2" onClick={() => setActions([...actions, { type: "add_tag", value: "" }])}>
            <Plus /> Add action
          </Button>
        </div>
      </div>
    </Dialog>
  )
}

export function RulesView() {
  const [dialog, setDialog] = useState<{ open: boolean; rule: Rule | null }>({ open: false, rule: null })
  const toggle = useMutate((id: string) => rulesApi.toggle(id), { invalidate: [["rules"]] })
  const duplicate = useMutate((id: string) => rulesApi.duplicate(id), { success: "Rule duplicated", invalidate: [["rules"]] })
  return (
    <>
      <PageHeader
        title="Automations"
        description="Rules react to what customers do: greet, route, tag and follow up without anyone lifting a finger."
        actions={
          <Button onClick={() => setDialog({ open: true, rule: null })}>
            <Plus /> New rule
          </Button>
        }
      >
        <AutomationsNav />
      </PageHeader>
      <CrudSection<Rule>
        queryKey={["rules"]}
        api={{ list: rulesApi.list, remove: rulesApi.remove }}
        entity="Rule"
        onRowClick={(r) => setDialog({ open: true, rule: r })}
        rowActions={(r) => [
          { label: "Edit", icon: <Pencil />, onSelect: () => setDialog({ open: true, rule: r }) },
          { label: "Duplicate", icon: <Copy />, onSelect: () => duplicate.mutate(r.id) },
        ]}
        empty={{ title: "No rules yet", description: "Start with a welcome message for new contacts or an away message outside business hours." }}
        columns={[
          {
            key: "active",
            header: "On",
            className: "w-16",
            cell: (r) => (
              <span onClick={(e) => e.stopPropagation()}>
                <Switch checked={r.is_active} onCheckedChange={() => toggle.mutate(r.id)} label={`Turn ${r.name} ${r.is_active ? "off" : "on"}`} />
              </span>
            ),
          },
          { key: "name", header: "Rule", cell: (r) => <span className="font-medium">{r.name}</span> },
          {
            key: "trigger",
            header: "When",
            hideOnMobile: true,
            cell: (r) => <span className="text-muted">{TRIGGERS.find((t) => t.value === triggerOf(r))?.label ?? humanize(triggerOf(r))}</span>,
          },
          {
            key: "actions",
            header: "Then",
            hideOnMobile: true,
            cell: (r) => (
              <span className="flex flex-wrap gap-1">
                {((r.actions as Action[]) ?? []).slice(0, 3).map((a, i) => (
                  <Badge key={i} tone="accent">
                    {ACTIONS.find((x) => x.value === a.type)?.label ?? humanize(a.type)}
                  </Badge>
                ))}
              </span>
            ),
          },
          { key: "run_count", header: "Runs", hideOnMobile: true, cell: (r) => <span className="tabular-nums">{formatNumber(r.run_count)}</span> },
          { key: "last_run_at", header: "Last run", hideOnMobile: true, cell: (r) => <span className="text-muted">{r.last_run_at ? timeAgo(r.last_run_at) : "Never"}</span> },
        ]}
      />
      <RuleDialog open={dialog.open} rule={dialog.rule} onClose={() => setDialog({ open: false, rule: null })} />
    </>
  )
}
