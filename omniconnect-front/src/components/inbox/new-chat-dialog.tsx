"use client"

import { useState } from "react"
import { useQuery, useQueryClient } from "@tanstack/react-query"
import { MessageSquarePlus, Search, UserPlus } from "lucide-react"
import { toast } from "sonner"
import { contactsApi } from "@/api/contacts.api"
import { conversationsApi, type StartConversationBody } from "@/api/inbox.api"
import { Avatar } from "@/components/ui/avatar"
import { Button } from "@/components/ui/button"
import { Dialog } from "@/components/ui/dialog"
import { Field, Input } from "@/components/ui/input"
import { Tabs } from "@/components/ui/tabs"
import { SkeletonRows } from "@/components/ui/skeleton"
import { EmptyState } from "@/components/shared/states"
import { TemplatePicker } from "@/components/inbox/template-picker"
import { ConnectWhatsAppNotice, useWhatsAppConnected } from "@/components/templates/channel-notice"
import { useDebounce } from "@/hooks/use-debounce"
import { errorMessage } from "@/lib/http"
import { contactPhone } from "@/lib/phone"
import { cn } from "@/lib/utils"
import type { Contact, Conversation, MessageTemplate } from "@/types/models"

type Target = { kind: "contact"; contact: Contact } | { kind: "number"; country_code?: string; contact_no: string; name?: string }

/**
 * Start a conversation: pick a contact or type a number, then send an approved template (WhatsApp only lets a
 * business open a chat with a template; inside the 24-hour window an existing contact's chat can be opened directly).
 */
export function NewChatDialog({ open, onClose, onStarted }: { open: boolean; onClose: () => void; onStarted: (c: Conversation) => void }) {
  const qc = useQueryClient()
  const connected = useWhatsAppConnected()
  const [mode, setMode] = useState<"contact" | "number">("contact")
  const [search, setSearch] = useState("")
  const s = useDebounce(search, 300)
  const [cc, setCc] = useState("91")
  const [number, setNumber] = useState("")
  const [name, setName] = useState("")
  const [target, setTarget] = useState<Target | null>(null)
  const [busy, setBusy] = useState(false)
  const contacts = useQuery({
    queryKey: ["contacts", "new-chat", s],
    queryFn: () => contactsApi.list({ search: s || undefined, per_page: 20 }),
    enabled: open && mode === "contact",
  })

  const reset = () => {
    setTarget(null)
    setSearch("")
    setNumber("")
    setName("")
  }
  const close = () => {
    reset()
    onClose()
  }

  const who = (t: Target): Omit<StartConversationBody, "template"> =>
    t.kind === "contact" ? { contact_id: t.contact.id } : { contact_no: t.contact_no, country_code: t.country_code, name: t.name }

  const start = async (t: Target, template?: { tpl: MessageTemplate; vars: Record<string, unknown> }) => {
    setBusy(true)
    try {
      const conv = await conversationsApi.start({
        ...who(t),
        ...(template ? { template: { name: template.tpl.name, language: template.tpl.language, variables: template.vars } } : {}),
      } as StartConversationBody)
      toast.success(template ? "Template sent, chat started" : "Chat opened")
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
    const raw = number.trim()
    if (raw.replace(/\D/g, "").length < 6) return null
    const international = /^(\+|00)/.test(raw)
    return { kind: "number", contact_no: international ? raw : raw.replace(/\D/g, ""), country_code: international ? undefined : cc, name: name.trim() || undefined }
  }

  return (
    <>
      <Dialog
        open={open && !target}
        onClose={close}
        title="New chat"
        description="Choose who to message. You'll pick an approved template next, since WhatsApp requires one to start a conversation."
        footer={
          mode === "number" ? (
            <>
              <Button variant="ghost" onClick={close}>
                Cancel
              </Button>
              <Button
                disabled={!numberTarget() || connected === false}
                onClick={() => {
                  const t = numberTarget()
                  if (t) setTarget(t)
                }}
              >
                Choose template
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
          {connected === false && <ConnectWhatsAppNotice>Connect a number to start conversations.</ConnectWhatsAppNotice>}
          <Tabs<"contact" | "number">
            size="sm"
            value={mode}
            onChange={setMode}
            items={[
              { value: "contact", label: "Existing contact" },
              { value: "number", label: "New number" },
            ]}
          />
          {mode === "contact" ? (
            <div className="rounded-xl border border-border">
              <div className="border-b border-border p-2">
                <Input icon={<Search />} autoFocus value={search} onChange={(e) => setSearch(e.target.value)} placeholder="Search name, number or email" className="h-9" aria-label="Search contacts" />
              </div>
              <ul className="scrollbar-thin max-h-72 overflow-y-auto p-1">
                {contacts.isLoading && <SkeletonRows rows={3} className="p-2" />}
                {!contacts.isLoading && !contacts.data?.items.length && (
                  <EmptyState
                    compact
                    title="No matching contacts"
                    description="Try another search, or message a new number."
                    action={
                      <Button size="sm" variant="outline" onClick={() => setMode("number")}>
                        <UserPlus /> New number
                      </Button>
                    }
                  />
                )}
                {(contacts.data?.items ?? []).map((c) => (
                  <li key={c.id}>
                    <div className={cn("flex items-center gap-3 rounded-lg px-2 py-1.5 hover:bg-surface-2", c.is_blocked && "opacity-60")}>
                      <Avatar name={c.name} size={32} />
                      <span className="min-w-0 flex-1">
                        <span className="block truncate text-sm font-medium">{c.name}</span>
                        <span className="text-xs text-muted tabular-nums">{c.is_blocked ? "Blocked" : contactPhone(c)}</span>
                      </span>
                      <Button size="sm" variant="ghost" disabled={busy || !!c.is_blocked} onClick={() => start({ kind: "contact", contact: c })} title="Open the chat without sending (works inside the 24-hour window)">
                        Open chat
                      </Button>
                      <Button size="sm" disabled={busy || !!c.is_blocked || connected === false} onClick={() => setTarget({ kind: "contact", contact: c })}>
                        <MessageSquarePlus /> Template
                      </Button>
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
                if (t && connected !== false) setTarget(t)
              }}
            >
              <div className="grid grid-cols-[96px_1fr] gap-3">
                <Field label="Country code" htmlFor="nc-cc">
                  <Input id="nc-cc" value={cc} inputMode="numeric" onChange={(e) => setCc(e.target.value.replace(/\D/g, ""))} />
                </Field>
                <Field label="WhatsApp number" htmlFor="nc-number" required>
                  <Input id="nc-number" type="tel" value={number} onChange={(e) => setNumber(e.target.value)} placeholder="9876543210 or +447911123456" />
                </Field>
              </div>
              <Field label="Name" htmlFor="nc-name" hint="Saved on the new contact. Optional.">
                <Input id="nc-name" value={name} onChange={(e) => setName(e.target.value)} />
              </Field>
              <button type="submit" hidden />
            </form>
          )}
        </div>
      </Dialog>
      <TemplatePicker
        open={open && !!target}
        onClose={() => setTarget(null)}
        sending={busy}
        submitLabel="Send and start chat"
        onSend={(tpl, vars) => target && start(target, { tpl, vars })}
      />
    </>
  )
}
