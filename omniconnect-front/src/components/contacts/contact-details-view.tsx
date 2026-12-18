"use client"

import { useState } from "react"
import { useRouter, useSearchParams } from "next/navigation"
import { useInfiniteQuery, useQuery } from "@tanstack/react-query"
import { BellOff, BellRing, CalendarPlus, Handshake, Megaphone, MessageSquarePlus, MessagesSquare, Pencil, Plus, ShoppingBag, StickyNote, Trash2 } from "lucide-react"
import { toast } from "sonner"
import { contactsApi } from "@/api/contacts.api"
import { appointmentsApi, dealsApi, pipelinesApi } from "@/api/crm.api"
import { conversationsApi } from "@/api/inbox.api"
import { Avatar } from "@/components/ui/avatar"
import { Badge } from "@/components/ui/badge"
import { Button } from "@/components/ui/button"
import { Card, CardBody, CardHeader } from "@/components/ui/card"
import { Select, Textarea } from "@/components/ui/input"
import { Skeleton } from "@/components/ui/skeleton"
import { Tabs } from "@/components/ui/tabs"
import { PageHeader } from "@/components/shared/page-header"
import { confirm } from "@/components/shared/confirm"
import { EmptyState, ErrorState } from "@/components/shared/states"
import { ContactFormDialog } from "@/components/contacts/contact-form"
import { saveContact } from "@/components/contacts/number-change"
import { LIFECYCLE } from "@/components/contacts/lifecycle"
import { AppointmentDialog, APPOINTMENT_STATUS } from "@/components/crm/appointment-dialog"
import { TintDot } from "@/components/crm/crm-shared"
import { DealDialog } from "@/components/crm/deal-dialog"
import { useMutate } from "@/hooks/use-mutate"
import { useWorkspaceZone } from "@/hooks/use-workspace-zone"
import { errorMessage } from "@/lib/http"
import { attributesToList, contactPhone } from "@/lib/phone"
import { canAccess } from "@/lib/rbac"
import { useT } from "@/lib/i18n"
import { formatCurrency, formatDate, timeAgo } from "@/lib/utils"
import { dateIn, formatDay, formatTimeIn } from "@/lib/zoned"
import { useRoles } from "@/store/auth-store"
import type { ActivityType, Appointment, Deal } from "@/types/crm"
import type { LifecycleStage } from "@/types/models"

const ACTIVITY_ICON: Record<ActivityType, React.ReactNode> = {
  note: <StickyNote />,
  deal: <Handshake />,
  appointment: <CalendarPlus />,
  campaign: <Megaphone />,
  order: <ShoppingBag />,
  chat: <MessagesSquare />,
}

type Tab = "activity" | "deals" | "appointments"

export function ContactDetailsView() {
  const tr = useT()
  const id = useSearchParams().get("id")
  const router = useRouter()
  const zone = useWorkspaceZone()
  const canDelete = canAccess(useRoles(), "contacts")
  const canChat = canAccess(useRoles(), "inbox")
  const [tab, setTab] = useState<Tab>("activity")
  const [editing, setEditing] = useState(false)
  const [deal, setDeal] = useState<{ deal?: Deal } | null>(null)
  const [appointment, setAppointment] = useState<{ appointment?: Appointment } | null>(null)

  const q = useQuery({ queryKey: ["contact", id], queryFn: () => contactsApi.get(id!), enabled: !!id })
  const deals = useQuery({ queryKey: ["deals", "contact", id], queryFn: () => dealsApi.list({ contact_id: id!, per_page: 100 }), enabled: !!id })
  const appointments = useQuery({ queryKey: ["appointments", "contact", id], queryFn: () => appointmentsApi.list({ contact_id: id!, per_page: 100 }), enabled: !!id })
  const pipelines = useQuery({ queryKey: ["pipelines"], queryFn: pipelinesApi.list })
  const pipeline = pipelines.data?.find((p) => p.id === deal?.deal?.pipeline_id) ?? pipelines.data?.find((p) => p.is_default) ?? pipelines.data?.[0]
  const stats = useQuery({ queryKey: ["pipeline-stats", pipeline?.id], queryFn: () => pipelinesApi.stats(pipeline!.id), enabled: !!pipeline })
  const currency = stats.data?.currency ?? "INR"

  const update = useMutate((body: Parameters<typeof contactsApi.update>[1]) => saveContact(id!, body), {
    success: "Contact saved",
    invalidate: [["contacts"], ["contact", id]],
  })
  const remove = useMutate(() => contactsApi.remove(id!), { success: "Contact deleted", invalidate: [["contacts"]], onSuccess: () => router.push("/contacts") })

  if (!id) return <EmptyState title="No contact selected" description="Open a contact from the list." />
  if (q.error) return <ErrorState error={q.error} onRetry={() => q.refetch()} />
  const c = q.data
  if (!c) return <Skeleton className="h-[480px] rounded-[var(--radius-lg)]" />
  const attributes = attributesToList(c.attributes)
  const ref = { id: c.id, name: c.name }

  const startChat = async () => {
    try {
      const conversation = await conversationsApi.create(c.id)
      router.push(`/inbox?c=${conversation.id}`)
    } catch (e) {
      toast.error(errorMessage(e))
    }
  }

  return (
    <>
      <PageHeader
        back={canDelete ? "/contacts" : undefined}
        title={
          <span className="flex items-center gap-3">
            <Avatar name={c.name} size={44} />
            <span className="min-w-0 truncate">{c.name}</span>
          </span>
        }
        description={[contactPhone(c), c.company].filter(Boolean).join(", ")}
        actions={
          <>
            {canChat && (
              <Button onClick={startChat}>
                <MessageSquarePlus /> Message
              </Button>
            )}
            <Button variant="outline" onClick={() => setEditing(true)}>
              <Pencil /> Edit
            </Button>
            <Button
              variant="outline"
              loading={update.isPending}
              title={tr(c.is_muted ? "Alerts for this contact are off" : "Stop alerts for this contact's messages")}
              onClick={() => update.mutate({ is_muted: !c.is_muted })}
            >
              {c.is_muted ? <BellRing /> : <BellOff />} {c.is_muted ? "Unmute" : "Mute"}
            </Button>
            {canDelete && (
              <Button
                variant="ghost"
                size="icon"
                aria-label="Delete contact"
                onClick={async () => {
                  if (await confirm({ title: tr("Delete {name}?", { name: c.name }), description: "Their chats, notes and appointments are deleted too. Deals are kept.", danger: true, confirmLabel: "Delete" }))
                    remove.mutate(undefined)
                }}
              >
                <Trash2 />
              </Button>
            )}
          </>
        }
      />
      <div className="grid grid-cols-1 gap-5 lg:grid-cols-[320px_1fr]">
        <div className="space-y-5">
          <Card>
            <CardHeader title="Details" />
            <CardBody>
              <dl className="grid grid-cols-[104px_1fr] items-center gap-y-3 text-sm">
                <dt className="text-muted">{tr("Stage")}</dt>
                <dd>
                  <Select
                    aria-label={tr("Lifecycle stage")}
                    className="h-9"
                    value={c.lifecycle_stage ?? ""}
                    disabled={update.isPending}
                    onChange={(e) => update.mutate({ lifecycle_stage: (e.target.value || null) as LifecycleStage | null })}
                  >
                    <option value="">Not set</option>
                    {Object.entries(LIFECYCLE).map(([v, s]) => (
                      <option key={v} value={v}>
                        {s.label}
                      </option>
                    ))}
                  </Select>
                </dd>
                <dt className="text-muted">{tr("Company")}</dt>
                <dd className="truncate">{c.company || "—"}</dd>
                <dt className="text-muted">{tr("Email")}</dt>
                <dd className="truncate">{c.email || "—"}</dd>
                <dt className="text-muted">{tr("Source")}</dt>
                <dd>{c.source || "—"}</dd>
                <dt className="text-muted">{tr("Added")}</dt>
                <dd>{formatDate(c.created_at)}</dd>
                <dt className="self-start text-muted">{tr("Tags")}</dt>
                <dd className="flex flex-wrap gap-1">{c.tags?.length ? c.tags.map((t) => <Badge key={t} tone="accent">{t}</Badge>) : "—"}</dd>
                <dt className="self-start text-muted">{tr("Messages")}</dt>
                <dd className="flex flex-wrap gap-1">
                  <Badge tone={c.allow_campaign === false ? "warning" : "success"}>{tr(c.allow_campaign === false ? "Opted out of campaigns" : "Can receive campaigns")}</Badge>
                  {c.email_opted_out && <Badge tone="warning">{tr("Unsubscribed from email")}</Badge>}
                  {c.is_muted && <Badge>{tr("Muted")}</Badge>}
                  {c.is_blocked && <Badge tone="danger">{tr("Blocked")}</Badge>}
                  {c.email && (
                    <button
                      type="button"
                      className="text-xs font-medium text-primary hover:underline disabled:opacity-60"
                      disabled={update.isPending}
                      onClick={() => update.mutate({ email_opted_out: !c.email_opted_out })}
                    >
                      {c.email_opted_out ? tr("Send marketing email again") : tr("Stop marketing email")}
                    </button>
                  )}
                </dd>
              </dl>
            </CardBody>
          </Card>
          {attributes.length > 0 && (
            <Card>
              <CardHeader title="Attributes" />
              <CardBody>
                <dl className="space-y-2 text-sm">
                  {attributes.map((a) => (
                    <div key={a.key} className="flex gap-3">
                      <dt className="w-28 shrink-0 truncate text-muted">{a.key}</dt>
                      <dd className="min-w-0 break-words">{a.value}</dd>
                    </div>
                  ))}
                </dl>
              </CardBody>
            </Card>
          )}
        </div>

        <div className="min-w-0">
          <div className="mb-4 flex flex-wrap items-center justify-between gap-2">
            <Tabs<Tab>
              value={tab}
              onChange={setTab}
              items={[
                { value: "activity", label: "Activity" },
                { value: "deals", label: "Deals", count: deals.data?.pagination.total },
                { value: "appointments", label: "Appointments", count: appointments.data?.pagination.total },
              ]}
            />
            {tab === "deals" && (
              <Button size="sm" disabled={!pipeline} onClick={() => setDeal({})}>
                <Plus /> New deal
              </Button>
            )}
            {tab === "appointments" && (
              <Button size="sm" onClick={() => setAppointment({})}>
                <Plus /> New appointment
              </Button>
            )}
          </div>

          {tab === "activity" && <ActivityFeed contactId={c.id} />}
          {tab === "deals" && (
            <Card>
              {deals.error ? (
                <ErrorState error={deals.error} onRetry={() => deals.refetch()} />
              ) : deals.data?.items.length === 0 ? (
                <EmptyState compact icon={<Handshake />} title="No deals yet" description="Add one to follow this contact through a pipeline." />
              ) : (
                <ul className="divide-y divide-border">
                  {deals.data?.items.map((d) => (
                    <li key={d.id}>
                      <button type="button" onClick={() => setDeal({ deal: d })} className="flex w-full items-center gap-3 px-5 py-3 text-left hover:bg-surface-2/60">
                        <TintDot color={d.stage_color} />
                        <span className="min-w-0 flex-1">
                          <span className="block truncate text-sm font-medium">{d.title}</span>
                          <span className="block truncate text-xs text-muted">
                            {d.stage_name}
                            {d.owner_name ? `, ${d.owner_name}` : ""}
                          </span>
                        </span>
                        <span className="font-display text-sm font-semibold tabular-nums">{formatCurrency(d.value, currency)}</span>
                      </button>
                    </li>
                  ))}
                </ul>
              )}
            </Card>
          )}
          {tab === "appointments" && (
            <Card>
              {appointments.error ? (
                <ErrorState error={appointments.error} onRetry={() => appointments.refetch()} />
              ) : appointments.data?.items.length === 0 ? (
                <EmptyState compact icon={<CalendarPlus />} title="No appointments yet" description="Book one here, or send them a booking link." />
              ) : (
                <ul className="divide-y divide-border">
                  {appointments.data?.items.map((a) => (
                    <li key={a.id}>
                      <button type="button" onClick={() => setAppointment({ appointment: a })} className="flex w-full items-center gap-3 px-5 py-3 text-left hover:bg-surface-2/60">
                        <TintDot color={a.staff_color} />
                        <span className="min-w-0 flex-1">
                          <span className="block truncate text-sm font-medium">{a.service_name ?? tr("Appointment")}</span>
                          <span className="block truncate text-xs text-muted">
                            {formatDay(dateIn(a.starts_at, zone), { weekday: "short", month: "short", day: "numeric", year: "numeric" })}, {formatTimeIn(a.starts_at, zone)}
                            {a.staff_name ? ` ${tr("with {name}", { name: a.staff_name })}` : ""}
                          </span>
                        </span>
                        <Badge tone={APPOINTMENT_STATUS[a.status].tone}>{tr(APPOINTMENT_STATUS[a.status].label)}</Badge>
                      </button>
                    </li>
                  ))}
                </ul>
              )}
            </Card>
          )}
        </div>
      </div>

      <ContactFormDialog open={editing} onClose={() => setEditing(false)} contact={c} onSubmit={(b) => update.mutateAsync(b)} />
      {deal && pipeline && <DealDialog key={deal.deal?.id ?? "new"} deal={deal.deal} contact={ref} stages={pipeline.stages} currency={currency} onClose={() => setDeal(null)} />}
      {appointment && <AppointmentDialog key={appointment.appointment?.id ?? "new"} appointment={appointment.appointment} contact={ref} zone={zone} onClose={() => setAppointment(null)} />}
    </>
  )
}

function ActivityFeed({ contactId }: { contactId: string }) {
  const [note, setNote] = useState("")
  const t = useT()
  const key = ["contact-activity", contactId]
  const feed = useInfiniteQuery({
    queryKey: key,
    queryFn: ({ pageParam }) => contactsApi.activity(contactId, pageParam),
    initialPageParam: undefined as string | undefined,
    getNextPageParam: (last) => last.next_before ?? undefined,
  })
  const add = useMutate((body: string) => contactsApi.addNote(contactId, body), { invalidate: [key], onSuccess: () => setNote("") })
  const remove = useMutate((noteId: string) => contactsApi.removeNote(contactId, noteId), { success: "Note deleted", invalidate: [key] })
  const items = feed.data?.pages.flatMap((p) => p.items) ?? []

  return (
    <Card>
      <form
        className="border-b border-border p-4"
        onSubmit={(e) => {
          e.preventDefault()
          if (note.trim()) add.mutate(note.trim())
        }}
      >
        <Textarea value={note} onChange={(e) => setNote(e.target.value)} placeholder="Add a note. Only your team sees it." aria-label={t("New note")} className="min-h-[72px]" maxLength={5000} />
        <div className="mt-2 flex justify-end">
          <Button type="submit" size="sm" loading={add.isPending} disabled={!note.trim()}>
            <StickyNote /> Add note
          </Button>
        </div>
      </form>
      {feed.error ? (
        <ErrorState error={feed.error} onRetry={() => feed.refetch()} />
      ) : feed.isLoading ? (
        <div className="space-y-3 p-5">
          <Skeleton className="h-10" />
          <Skeleton className="h-10" />
        </div>
      ) : items.length === 0 ? (
        <EmptyState compact title="Nothing here yet" description="Notes, deals, appointments, campaigns and orders show up here." />
      ) : (
        <ol className="p-5">
          {items.map((i, n) => (
            <li key={`${i.type}-${i.id}`} className="group relative flex gap-3 pb-5 last:pb-0">
              {n < items.length - 1 && <span aria-hidden className="absolute bottom-0 left-4 top-9 w-px bg-border" />}
              <span className="flex size-8 shrink-0 items-center justify-center rounded-full bg-surface-2 text-muted [&_svg]:size-4">{ACTIVITY_ICON[i.type]}</span>
              <div className="min-w-0 flex-1 pt-1">
                <div className="flex items-start justify-between gap-2">
                  <p className="text-sm font-medium">{i.title}</p>
                  {i.type === "note" && (
                    <button
                      type="button"
                      aria-label={t("Delete note")}
                      className="text-muted opacity-0 transition-opacity hover:text-danger focus-visible:opacity-100 group-hover:opacity-100 pointer-coarse:opacity-100"
                      onClick={async () => {
                        if (await confirm({ title: "Delete this note?", danger: true, confirmLabel: "Delete" })) remove.mutate(i.id)
                      }}
                    >
                      <Trash2 className="size-4" />
                    </button>
                  )}
                </div>
                {i.detail && <p className="mt-0.5 whitespace-pre-wrap break-words text-sm text-muted">{i.detail}</p>}
                <p className="mt-1 text-xs text-muted" title={formatDate(i.at, true)}>
                  {i.by ? `${i.by}, ` : ""}
                  {timeAgo(i.at)}
                </p>
              </div>
            </li>
          ))}
        </ol>
      )}
      {feed.hasNextPage && (
        <div className="border-t border-border p-3 text-center">
          <Button variant="ghost" size="sm" loading={feed.isFetchingNextPage} onClick={() => feed.fetchNextPage()}>
            Show older activity
          </Button>
        </div>
      )}
    </Card>
  )
}
