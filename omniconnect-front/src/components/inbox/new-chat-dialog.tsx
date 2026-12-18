"use client"

import { useState } from "react"
import { useQuery, useQueryClient } from "@tanstack/react-query"
import { ArrowLeft, MessageSquarePlus, Search, UserPlus } from "lucide-react"
import { toast } from "sonner"
import { contactsApi } from "@/api/contacts.api"
import { conversationsApi, type StartChannel, type StartConversationBody } from "@/api/inbox.api"
import { Avatar } from "@/components/ui/avatar"
import { Button } from "@/components/ui/button"
import { Dialog } from "@/components/ui/dialog"
import { Field, Input, Select, Textarea } from "@/components/ui/input"
import { Tabs } from "@/components/ui/tabs"
import { SkeletonRows } from "@/components/ui/skeleton"
import { EmptyState } from "@/components/shared/states"
import { TemplatePicker } from "@/components/inbox/template-picker"
import { ConnectWhatsAppNotice, useWhatsAppConnected } from "@/components/templates/channel-notice"
import { useDebounce } from "@/hooks/use-debounce"
import { CHANNELS } from "@/lib/channels"
import { errorMessage } from "@/lib/http"
import { contactPhone } from "@/lib/phone"
import { cn } from "@/lib/utils"
import type { Contact, Conversation, MessageTemplate } from "@/types/models"
import { T, translate, useT } from "@/lib/i18n"

type Target =
  | { kind: "contact"; contact: Pick<Contact, "id" | "name"> & { phone?: string | null } }
  | { kind: "number"; country_code?: string; contact_no: string; name?: string }
  | { kind: "email"; email: string; name?: string }

type Row = { id: string; name: string; sub: string; blocked: boolean; contact: Pick<Contact, "id" | "name"> & { phone?: string | null } }

const channelLabel = (c: StartChannel) => (c.connection_id ? `${CHANNELS[c.channel]?.label ?? c.channel}: ${c.name}` : c.name)

/**
 * Start a conversation. WhatsApp: pick a contact or type a number, then send an approved template (WhatsApp only lets a
 * business open a chat with a template). SMS: any number, with a first text. Telegram, Messenger and Instagram: only
 * people who wrote to that account before; Messenger and Instagram only within 24 hours of their last message.
 */
export function NewChatDialog({ open, onClose, onStarted }: { open: boolean; onClose: () => void; onStarted: (c: Conversation) => void }) {
  const qc = useQueryClient()
  const connected = useWhatsAppConnected()
  const [channelKey, setChannelKey] = useState("whatsapp")
  const [mode, setMode] = useState<"contact" | "number">("contact")
  const [search, setSearch] = useState("")
  const s = useDebounce(search, 300)
  const [cc, setCc] = useState("91")
  const [number, setNumber] = useState("")
  const [name, setName] = useState("")
  const [target, setTarget] = useState<Target | null>(null)
  const [text, setText] = useState("")
  const [subject, setSubject] = useState("")
  const [address, setAddress] = useState("")
  const [busy, setBusy] = useState(false)
  const tr = useT()

  const channels = useQuery({ queryKey: ["conversations", "start-channels"], queryFn: conversationsApi.startChannels, enabled: open })
  const list = channels.data ?? []
  const channel: StartChannel | undefined = list.find((c) => c.key === channelKey) ?? list.find((c) => c.can_start) ?? list[0]
  const isWhatsApp = !channel || channel.channel === "whatsapp"
  const isEmail = channel?.channel === "email"
  const reachAll = isWhatsApp || channel?.reach === "any_number" || channel?.reach === "any_email"
  const effectiveMode = reachAll ? mode : "contact"

  const contacts = useQuery({
    queryKey: ["contacts", "new-chat", s],
    queryFn: () => contactsApi.list({ search: s || undefined, per_page: 20 }),
    enabled: open && effectiveMode === "contact" && reachAll,
  })
  const reachable = useQuery({
    queryKey: ["conversations", "channel-contacts", channel?.connection_id, s],
    queryFn: () => conversationsApi.channelContacts(channel!.connection_id!, s),
    enabled: open && !reachAll && !!channel?.connection_id,
  })
  const rows: Row[] = reachAll
    ? (contacts.data?.items ?? []).map((c) => ({ id: c.id, name: c.name, sub: c.is_blocked ? tr("Blocked") : isEmail ? (c.email ?? tr("No email address")) : contactPhone(c), blocked: !!c.is_blocked, contact: c }))
    : (reachable.data ?? []).map((c) => ({ id: c.id, name: c.name, sub: c.is_blocked ? tr("Blocked") : c.phone || c.email || "", blocked: c.is_blocked, contact: c }))
  const loading = reachAll ? contacts.isLoading : reachable.isLoading

  const reset = () => {
    setTarget(null)
    setSearch("")
    setNumber("")
    setName("")
    setText("")
    setSubject("")
    setAddress("")
  }
  const close = () => {
    reset()
    onClose()
  }

  const who = (t: Target): Pick<StartConversationBody, never> & Record<string, string | undefined> =>
    t.kind === "contact" ? { contact_id: t.contact.id } : t.kind === "email" ? { email: t.email, name: t.name } : { contact_no: t.contact_no, country_code: t.country_code, name: t.name }

  const start = async (t: Target, extra: { template?: { tpl: MessageTemplate; vars: Record<string, unknown> }; text?: string } = {}) => {
    setBusy(true)
    try {
      const conv = await conversationsApi.start({
        ...who(t),
        ...(!isWhatsApp && channel?.connection_id ? { connection_id: channel.connection_id } : {}),
        ...(extra.text?.trim() ? { text: extra.text.trim() } : {}),
        ...(isEmail && subject.trim() ? { subject: subject.trim() } : {}),
        ...(extra.template ? { template: { name: extra.template.tpl.name, language: extra.template.tpl.language, variables: extra.template.vars } } : {}),
      } as StartConversationBody)
      if (conv.message?.status === "failed") toast.error(conv.message.error?.message ?? translate("The message could not be sent."))
      else toast.success(translate(extra.template ? "Template sent, chat started" : extra.text?.trim() ? "Message sent, chat started" : "Chat opened"))
      qc.invalidateQueries({ queryKey: ["conversations"] })
      qc.invalidateQueries({ queryKey: ["inbox-summary"] })
      reset()
      onStarted(conv)
    } catch (e) {
      toast.error(errorMessage(e))
    } finally {
      setBusy(false)
    }
  }

  const numberTarget = (): Target | null => {
    if (isEmail) {
      const e = address.trim()
      return /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(e) ? { kind: "email", email: e, name: name.trim() || undefined } : null
    }
    const raw = number.trim()
    if (raw.replace(/\D/g, "").length < 6) return null
    const international = /^(\+|00)/.test(raw)
    return { kind: "number", contact_no: international ? raw : raw.replace(/\D/g, ""), country_code: international ? undefined : cc, name: name.trim() || undefined }
  }

  const blocked = isWhatsApp ? connected === false : !channel?.can_start
  const windowed = channel?.channel === "messenger" || channel?.channel === "instagram"
  const composing = !isWhatsApp && !!target

  const description = isWhatsApp
    ? "Choose who to message. You'll pick an approved template next, since WhatsApp requires one to start a conversation."
    : channel?.reach === "any_number"
      ? "Choose a contact or type a number, then write the first message."
      : isEmail
        ? "Choose a contact or type an email address, then write the first email."
        : tr("{channel} can only reach people who wrote to this account before.", { channel: CHANNELS[channel?.channel ?? "telegram"]?.label ?? "" })

  return (
    <>
      <Dialog
        open={open && !(isWhatsApp && target)}
        onClose={close}
        title="New chat"
        description={description}
        footer={
          composing ? (
            <>
              <Button variant="ghost" onClick={() => setTarget(null)}>
                <ArrowLeft /> Back
              </Button>
              <Button variant="outline" disabled={busy} onClick={() => target && start(target)}>
                Open chat
              </Button>
              <Button disabled={busy || !text.trim()} loading={busy} onClick={() => target && start(target, { text })}>
                Send and start chat
              </Button>
            </>
          ) : effectiveMode === "number" ? (
            <>
              <Button variant="ghost" onClick={close}>
                Cancel
              </Button>
              <Button
                disabled={!numberTarget() || blocked}
                onClick={() => {
                  const t = numberTarget()
                  if (t) setTarget(t)
                }}
              >
                {isWhatsApp ? "Choose template" : "Next"}
              </Button>
            </>
          ) : (
            <Button variant="ghost" onClick={close}>
              Cancel
            </Button>
          )
        }
      >
        <div className="space-y-4">
          {list.length > 1 && !composing && (
            <Field label="Channel" htmlFor="nc-channel">
              <Select
                id="nc-channel"
                value={channel?.key ?? ""}
                onChange={(e) => {
                  setChannelKey(e.target.value)
                  setSearch("")
                  setMode("contact")
                }}
              >
                {list.map((c) => (
                  <option key={c.key} value={c.key}>
                    {channelLabel(c)}
                    {c.can_start ? "" : ` (${tr(c.reason ?? "unavailable")})`}
                  </option>
                ))}
              </Select>
            </Field>
          )}
          {channels.isSuccess && !list.length && (
            <EmptyState compact title="No channels to start a chat on" description="Ask an administrator to give you access to a channel." />
          )}
          {isWhatsApp && connected === false && <ConnectWhatsAppNotice><T>Connect a number to start conversations.</T></ConnectWhatsAppNotice>}
          {!isWhatsApp && channel && !channel.can_start && (
            <p className="rounded-lg bg-surface-2 px-3 py-2 text-sm text-muted">{tr(channel.reason ?? "This channel can't start chats right now.")} {tr("Turn it on in Settings, Channels.")}</p>
          )}

          {composing && target ? (
            <div className="space-y-4">
              <div className="flex items-center gap-3 rounded-xl border border-border px-3 py-2">
                <Avatar name={target.kind === "contact" ? target.contact.name : target.kind === "email" ? target.name || target.email : target.name || target.contact_no} size={32} />
                <span className="min-w-0 flex-1">
                  <span className="block truncate text-sm font-medium">{target.kind === "contact" ? target.contact.name : target.kind === "email" ? target.name || target.email : target.name || target.contact_no}</span>
                  <span className="text-xs text-muted">{channel ? channelLabel(channel) : ""}</span>
                </span>
              </div>
              {isEmail && (
                <Field label="Subject" htmlFor="nc-subject" hint="Empty: 'Message from' and your sender name.">
                  <Input id="nc-subject" maxLength={255} value={subject} onChange={(e) => setSubject(e.target.value)} />
                </Field>
              )}
              <Field
                label="First message"
                htmlFor="nc-text"
                hint={windowed ? "Messenger and Instagram only allow messages within 24 hours of the customer's last message." : undefined}
              >
                <Textarea id="nc-text" rows={isEmail ? 8 : 4} autoFocus={!isEmail} value={text} maxLength={4096} onChange={(e) => setText(e.target.value)} />
              </Field>
            </div>
          ) : (
            <>
              {reachAll && (
                <Tabs<"contact" | "number">
                  size="sm"
                  value={effectiveMode}
                  onChange={setMode}
                  items={[
                    { value: "contact", label: "Existing contact" },
                    { value: "number", label: isEmail ? "New email address" : "New number" },
                  ]}
                />
              )}
              {effectiveMode === "contact" ? (
                <div className="rounded-xl border border-border">
                  <div className="border-b border-border p-2">
                    <Input icon={<Search />} autoFocus value={search} onChange={(e) => setSearch(e.target.value)} placeholder="Search name, number or email" className="h-9" aria-label="Search contacts" />
                  </div>
                  <ul className="scrollbar-thin max-h-72 overflow-y-auto p-1">
                    {loading && <SkeletonRows rows={3} className="p-2" />}
                    {!loading && !rows.length && (
                      <EmptyState
                        compact
                        title="No matching contacts"
                        description={isEmail ? "Try another search, or write to a new email address." : reachAll ? "Try another search, or message a new number." : "Only people who wrote to this account before can be reached here."}
                        action={
                          reachAll ? (
                            <Button size="sm" variant="outline" onClick={() => setMode("number")}>
                              <UserPlus /> {isEmail ? "New email address" : "New number"}
                            </Button>
                          ) : undefined
                        }
                      />
                    )}
                    {rows.map((r) => (
                      <li key={r.id}>
                        <div className={cn("flex items-center gap-3 rounded-lg px-2 py-1.5 hover:bg-surface-2", r.blocked && "opacity-60")}>
                          <Avatar name={r.name} size={32} />
                          <span className="min-w-0 flex-1">
                            <span className="block truncate text-sm font-medium">{r.name}</span>
                            <span className="text-xs text-muted tabular-nums">{r.sub}</span>
                          </span>
                          {isWhatsApp ? (
                            <>
                              <Button size="sm" variant="ghost" disabled={busy || r.blocked} onClick={() => start({ kind: "contact", contact: r.contact })} title={tr("Open the chat without sending (works inside the 24-hour window)")}>
                                Open chat
                              </Button>
                              <Button size="sm" disabled={busy || r.blocked || blocked} onClick={() => setTarget({ kind: "contact", contact: r.contact })}>
                                <MessageSquarePlus /> Template
                              </Button>
                            </>
                          ) : (
                            <Button size="sm" disabled={busy || r.blocked || blocked} onClick={() => setTarget({ kind: "contact", contact: r.contact })}>
                              <MessageSquarePlus /> Message
                            </Button>
                          )}
                        </div>
                      </li>
                    ))}
                  </ul>
                </div>
              ) : (
                <form
                  className="space-y-4"
                  onSubmit={(e) => {
                    e.preventDefault()
                    const t = numberTarget()
                    if (t && !blocked) setTarget(t)
                  }}
                >
                  {isEmail ? (
                    <Field label="Email address" htmlFor="nc-email" required>
                      <Input id="nc-email" type="email" autoFocus value={address} onChange={(e) => setAddress(e.target.value)} placeholder="name@example.com" />
                    </Field>
                  ) : (
                  <div className="grid grid-cols-[96px_1fr] gap-3">
                    <Field label="Country code" htmlFor="nc-cc">
                      <Input id="nc-cc" value={cc} inputMode="numeric" onChange={(e) => setCc(e.target.value.replace(/\D/g, ""))} />
                    </Field>
                    <Field label={isWhatsApp ? "WhatsApp number" : "Phone number"} htmlFor="nc-number" required>
                      <Input id="nc-number" type="tel" value={number} onChange={(e) => setNumber(e.target.value)} placeholder="9876543210 or +447911123456" />
                    </Field>
                  </div>
                  )}
                  <Field label="Name" htmlFor="nc-name" hint="Saved on the new contact. Optional.">
                    <Input id="nc-name" value={name} onChange={(e) => setName(e.target.value)} />
                  </Field>
                  <button type="submit" hidden />
                </form>
              )}
            </>
          )}
        </div>
      </Dialog>
      <TemplatePicker
        open={open && isWhatsApp && !!target}
        onClose={() => setTarget(null)}
        sending={busy}
        submitLabel="Send and start chat"
        onSend={(tpl, vars) => target && start(target, { template: { tpl, vars } })}
      />
    </>
  )
}
