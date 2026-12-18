"use client"

import { useState } from "react"
import { Ban, ShieldBan } from "lucide-react"
import { blockedContactsApi, type BlockedContact } from "@/api/contacts.api"
import { Button } from "@/components/ui/button"
import { Dialog } from "@/components/ui/dialog"
import { Field, Input } from "@/components/ui/input"
import { DataTable } from "@/components/shared/data-table"
import { PageHeader } from "@/components/shared/page-header"
import { confirm } from "@/components/shared/confirm"
import { ContactsNav } from "@/components/contacts/contacts-nav"
import { useList } from "@/hooks/use-list"
import { useMutate } from "@/hooks/use-mutate"
import { ApiError } from "@/lib/http"
import { formatDate } from "@/lib/utils"
import { T, useT } from "@/lib/i18n"

function BlockNumberDialog({ open, onClose }: { open: boolean; onClose: () => void }) {
  const [cc, setCc] = useState("91")
  const [number, setNumber] = useState("")
  const [name, setName] = useState("")
  const [error, setError] = useState<string | null>(null)
  const block = useMutate(
    () => {
      const raw = number.trim()
      // "+44…" / "0044…" carry their own country code; anything else uses the code field.
      const international = /^(\+|00)/.test(raw)
      return blockedContactsApi.block({
        country_code: international ? undefined : cc,
        contact_no: international ? raw : raw.replace(/\D/g, ""),
        name: name.trim() || undefined,
      })
    },
    {
      success: "Number blocked",
      invalidate: [["blocked-contacts"], ["contacts"]],
      onSuccess: () => {
        setNumber("")
        setName("")
        setError(null)
        onClose()
      },
    },
  )
  const submit = () =>
    block.mutate(undefined, {
      onError: (e) => setError(e instanceof ApiError && e.errors ? (Object.values(e.errors)[0]?.[0] ?? e.message) : null),
    })
  return (
    <Dialog
      open={open}
      onClose={onClose}
      size="sm"
      title="Block a number"
      description="They won't be able to message you, and campaigns skip them. If WhatsApp is connected, the number is blocked there too."
      footer={
        <>
          <Button variant="ghost" onClick={onClose}>
            Cancel
          </Button>
          <Button variant="danger" loading={block.isPending} disabled={number.replace(/\D/g, "").length < 6} onClick={submit}>
            <Ban /> Block number
          </Button>
        </>
      }
    >
      <form
        className="space-y-4"
        onSubmit={(e) => {
          e.preventDefault()
          if (number.replace(/\D/g, "").length >= 6) submit()
        }}
      >
        <div className="grid grid-cols-[96px_1fr] gap-3">
          <Field label="Country code" htmlFor="block-cc">
            <Input id="block-cc" value={cc} onChange={(e) => setCc(e.target.value.replace(/\D/g, ""))} inputMode="numeric" />
          </Field>
          <Field label="WhatsApp number" htmlFor="block-number" error={error ?? undefined} required>
            <Input id="block-number" type="tel" autoFocus value={number} onChange={(e) => setNumber(e.target.value)} placeholder="9876543210 or +447911123456" />
          </Field>
        </div>
        <Field label="Name" htmlFor="block-name" hint="Optional, used if this number isn't a contact yet.">
          <Input id="block-name" value={name} onChange={(e) => setName(e.target.value)} />
        </Field>
        <button type="submit" hidden />
      </form>
    </Dialog>
  )
}

/** Blocked numbers: list, block by number, unblock. Shown under Contacts and in Settings. */
export function BlockedNumbersView({ inSettings = false }: { inSettings?: boolean }) {
  const [blocking, setBlocking] = useState(false)
  const t = useT()
  const list = useList<BlockedContact>(["blocked-contacts"], blockedContactsApi.list)
  const unblock = useMutate((r: BlockedContact) => (r.id ? blockedContactsApi.unblockById(r.id) : blockedContactsApi.unblock(r.wa_id)), {
    success: "Contact unblocked",
    invalidate: [["blocked-contacts"], ["contacts"]],
  })
  const label = (r: BlockedContact) => r.phone ?? `+${r.wa_id}`
  return (
    <>
      <PageHeader
        title="Blocked contacts"
        description="Blocked numbers can't message you, and are skipped by campaigns."
        actions={
          <Button onClick={() => setBlocking(true)}>
            <ShieldBan /> Block number
          </Button>
        }
      >
        {!inSettings && <ContactsNav />}
      </PageHeader>
      <DataTable<BlockedContact>
        rows={list.items}
        rowKey={(r) => r.id ?? r.wa_id}
        loading={list.isLoading}
        fetching={list.isFetching}
        error={list.error}
        onRetry={() => list.refetch()}
        pagination={list.pagination}
        onPageChange={list.setPage}
        search={list.search}
        onSearch={list.setSearch}
        searchPlaceholder="Search blocked numbers"
        empty={{
          title: "No one is blocked",
          description: "Block a number here, or from its conversation in the inbox.",
          icon: <Ban />,
          action: (
            <Button size="sm" onClick={() => setBlocking(true)}>
              <ShieldBan /> Block number
            </Button>
          ),
        }}
        columns={[
          { key: "name", header: "Contact", cell: (r) => <span className="font-medium">{r.name || t("Unknown")}</span> },
          { key: "wa_id", header: "WhatsApp number", cell: (r) => <span className="tabular-nums">{label(r)}</span> },
          { key: "blocked_at", header: "Blocked", hideOnMobile: true, cell: (r) => <span className="text-muted">{formatDate(r.blocked_at, true)}</span> },
          {
            key: "act",
            header: <span className="sr-only"><T>Actions</T></span>,
            className: "text-right",
            cell: (r) => (
              <Button
                size="sm"
                variant="outline"
                loading={unblock.isPending && unblock.variables?.wa_id === r.wa_id}
                onClick={async () => {
                  if (await confirm({ title: t("Unblock {name}?", { name: label(r) }), description: "They'll be able to message you again.", confirmLabel: "Unblock" })) unblock.mutate(r)
                }}
              >
                Unblock
              </Button>
            ),
          },
        ]}
      />
      <BlockNumberDialog open={blocking} onClose={() => setBlocking(false)} />
    </>
  )
}
