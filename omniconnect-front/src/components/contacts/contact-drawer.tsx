"use client"

import { useState } from "react"
import Link from "next/link"
import { useRouter } from "next/navigation"
import { useQuery } from "@tanstack/react-query"
import { MessageSquarePlus, Pencil, PhoneOutgoing, Plus, Trash2, X } from "lucide-react"
import { toast } from "sonner"
import { attributeKeysApi, contactsApi } from "@/api/contacts.api"
import { conversationsApi } from "@/api/inbox.api"
import { Sheet } from "@/components/ui/dialog"
import { Avatar } from "@/components/ui/avatar"
import { Badge } from "@/components/ui/badge"
import { Button } from "@/components/ui/button"
import { Input, Select } from "@/components/ui/input"
import { Skeleton } from "@/components/ui/skeleton"
import { ErrorState } from "@/components/shared/states"
import { confirm } from "@/components/shared/confirm"
import { ClickToCallDialog, useCanPhoneCall } from "@/components/calling/click-to-call-dialog"
import { ContactFormDialog } from "@/components/contacts/contact-form"
import { saveContact } from "@/components/contacts/number-change"
import { LifecycleBadge } from "@/components/contacts/lifecycle"
import { useMutate } from "@/hooks/use-mutate"
import { errorMessage } from "@/lib/http"
import { attributesToList, contactPhone } from "@/lib/phone"
import { formatDate } from "@/lib/utils"
import { canAccess } from "@/lib/rbac"
import { useT } from "@/lib/i18n"
import { useRoles } from "@/store/auth-store"

export function ContactDrawer({ id, onClose }: { id: string | null; onClose: () => void }) {
  const router = useRouter()
  const t = useT()
  const canChat = canAccess(useRoles(), "inbox") // starting a chat needs the operator role
  const q = useQuery({ queryKey: ["contact", id], queryFn: () => contactsApi.get(id!), enabled: !!id })
  const keys = useQuery({ queryKey: ["attribute-keys", "names"], queryFn: attributeKeysApi.names, enabled: !!id })
  const [editing, setEditing] = useState(false)
  // Exotel click-to-call: the member's own phone rings, then the contact's.
  const canPhoneCall = useCanPhoneCall()
  const [phoneCalling, setPhoneCalling] = useState(false)
  const [newKey, setNewKey] = useState("")
  const [newVal, setNewVal] = useState("")
  const c = q.data
  const attrs = attributesToList(c?.attributes)

  const inv = [["contacts"], ["contact", id]]
  const update = useMutate((body: Parameters<typeof contactsApi.update>[1]) => saveContact(id!, body), { success: "Contact saved", invalidate: inv })
  const remove = useMutate(() => contactsApi.remove(id!), { success: "Contact deleted", invalidate: [["contacts"]], onSuccess: onClose })

  const startChat = async () => {
    try {
      const conv = await conversationsApi.create(id!)
      router.push(`/inbox?c=${conv.id}`)
    } catch (e) {
      toast.error(errorMessage(e))
    }
  }

  return (
    <Sheet open={!!id} onClose={onClose} title="Contact">
      {q.isLoading ? (
        <div className="space-y-3 p-5">
          <Skeleton className="mx-auto size-16 rounded-full" />
          <Skeleton className="mx-auto h-4 w-40" />
          <Skeleton className="h-24 w-full" />
        </div>
      ) : q.error ? (
        <ErrorState error={q.error} onRetry={() => q.refetch()} />
      ) : c ? (
        <div>
          <div className="flex flex-col items-center gap-2 border-b border-border px-5 py-6 text-center">
            <Avatar name={c.name} size={64} />
            <p className="font-display text-xl font-semibold">{c.name}</p>
            <p className="text-sm text-muted">{contactPhone(c)}</p>
            <Link href={`/contacts/details?id=${c.id}`} className="text-sm font-medium text-primary hover:underline">
              {t("Open full page")}
            </Link>
            <div className="flex flex-wrap justify-center gap-1.5">
              {c.allow_campaign === false ? <Badge tone="warning">{t("Opted out of campaigns")}</Badge> : <Badge tone="success">{t("Can receive campaigns")}</Badge>}
              {c.lifecycle_stage && <LifecycleBadge stage={c.lifecycle_stage} />}
              {c.email_opted_out && <Badge tone="warning">{t("Unsubscribed from email")}</Badge>}
              {c.is_muted && <Badge>{t("Muted")}</Badge>}
              {c.is_blocked && <Badge tone="danger">{t("Blocked")}</Badge>}
            </div>
            <div className="mt-2 flex gap-2">
              {canChat && (
                <Button size="sm" onClick={startChat}>
                  <MessageSquarePlus /> Message
                </Button>
              )}
              {canPhoneCall && !!contactPhone(c) && !c.is_blocked && (
                <Button size="sm" variant="outline" onClick={() => setPhoneCalling(true)}>
                  <PhoneOutgoing /> Call
                </Button>
              )}
              <Button size="sm" variant="outline" onClick={() => setEditing(true)}>
                <Pencil /> Edit
              </Button>
              <Button
                size="sm"
                variant="ghost"
                aria-label="Delete contact"
                onClick={async () => {
                  if (await confirm({ title: t("Delete {name}?", { name: c.name }), description: "Their chats, notes and appointments are deleted too. Deals are kept.", danger: true, confirmLabel: "Delete" }))
                    remove.mutate(undefined)
                }}
              >
                <Trash2 />
              </Button>
            </div>
          </div>
          <dl className="grid grid-cols-[120px_1fr] gap-y-2.5 border-b border-border px-5 py-4 text-sm">
            <dt className="text-muted">{t("Company")}</dt>
            <dd className="truncate">{c.company || "—"}</dd>
            <dt className="text-muted">{t("Email")}</dt>
            <dd className="truncate">{c.email || "—"}</dd>
            <dt className="text-muted">{t("Source")}</dt>
            <dd>{c.source || "—"}</dd>
            <dt className="text-muted">{t("Added")}</dt>
            <dd>{formatDate(c.created_at)}</dd>
            <dt className="text-muted">{t("Tags")}</dt>
            <dd className="flex flex-wrap gap-1">{c.tags?.length ? c.tags.map((tag) => <Badge key={tag} tone="accent">{tag}</Badge>) : "—"}</dd>
          </dl>
          <div className="px-5 py-4">
            <h3 className="mb-3 font-sans text-sm font-semibold">{t("Attributes")}</h3>
            <ul className="space-y-1.5">
              {attrs.map((a) => (
                <li key={a.key} className="group flex items-center gap-2 rounded-lg bg-surface-2/60 px-3 py-2 text-sm">
                  <span className="w-28 shrink-0 truncate text-muted">{a.key}</span>
                  <span className="flex-1 truncate">{a.value}</span>
                  <button
                    aria-label={t("Remove {name}", { name: a.key })}
                    className="opacity-0 group-hover:opacity-100"
                    onClick={() => update.mutate({ attributes: attrs.filter((x) => x.key !== a.key) })}
                  >
                    <X className="size-3.5 text-muted hover:text-danger" />
                  </button>
                </li>
              ))}
              {attrs.length === 0 && <li className="text-sm text-muted">{t("No attributes yet.")}</li>}
            </ul>
            <form
              className="mt-3 flex gap-2"
              onSubmit={(e) => {
                e.preventDefault()
                if (!newKey || !newVal) return
                update.mutate(
                  { attributes: [...attrs.filter((x) => x.key !== newKey), { key: newKey, value: newVal }] },
                  {
                    onSuccess: () => {
                      setNewKey("")
                      setNewVal("")
                    },
                  },
                )
              }}
            >
              <Select value={newKey} onChange={(e) => setNewKey(e.target.value)} className="h-9 w-36" aria-label={t("Attribute")}>
                <option value="">Attribute</option>
                {(Array.isArray(keys.data) ? keys.data : []).map((k) => (
                  <option key={k} value={k}>
                    {k}
                  </option>
                ))}
              </Select>
              <Input value={newVal} onChange={(e) => setNewVal(e.target.value)} placeholder="Value" className="h-9" aria-label="Value" />
              <Button type="submit" size="icon" variant="secondary" aria-label="Add attribute" className="size-9">
                <Plus />
              </Button>
            </form>
          </div>
          {phoneCalling && <ClickToCallDialog onClose={() => setPhoneCalling(false)} contactId={c.id} name={c.name} />}
          <ContactFormDialog open={editing} onClose={() => setEditing(false)} contact={c} onSubmit={(b) => update.mutateAsync(b)} />
        </div>
      ) : null}
    </Sheet>
  )
}
