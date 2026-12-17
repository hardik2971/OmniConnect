"use client"

import { useState } from "react"
import { CheckCircle2, PlugZap, XCircle } from "lucide-react"
import { channelsApi, type ChannelConnection } from "@/api/channels.api"
import { emailChannelApi, type EmailEncryption, type EmailServerCheck, type EmailSettings } from "@/api/email.api"
import { Button } from "@/components/ui/button"
import { Dialog } from "@/components/ui/dialog"
import { Field, Input, Select } from "@/components/ui/input"
import { useMutate } from "@/hooks/use-mutate"
import { T, useT } from "@/lib/i18n"

type Values = Record<string, string>

/** Server settings of common providers. They all need IMAP switched on and, with two-step sign-in, an app password. */
const PROVIDERS: Record<string, { label: string; smtp: [string, string, EmailEncryption]; imap: [string, string, EmailEncryption] }> = {
  gmail: { label: "Gmail / Google Workspace", smtp: ["smtp.gmail.com", "465", "ssl"], imap: ["imap.gmail.com", "993", "ssl"] },
  outlook: { label: "Outlook / Microsoft 365", smtp: ["smtp.office365.com", "587", "tls"], imap: ["outlook.office365.com", "993", "ssl"] },
  zoho: { label: "Zoho Mail", smtp: ["smtp.zoho.com", "465", "ssl"], imap: ["imap.zoho.com", "993", "ssl"] },
  yahoo: { label: "Yahoo Mail", smtp: ["smtp.mail.yahoo.com", "465", "ssl"], imap: ["imap.mail.yahoo.com", "993", "ssl"] },
}

const SECURITY: { value: EmailEncryption; label: string }[] = [
  { value: "ssl", label: "SSL" },
  { value: "tls", label: "TLS (STARTTLS)" },
  { value: "none", label: "None" },
]

function body(v: Values): EmailSettings {
  const out: EmailSettings = {}
  for (const k of ["email", "from_name", "smtp_host", "smtp_username", "smtp_password", "imap_host", "imap_username", "imap_password"] as const) {
    if (v[k]?.trim()) out[k] = v[k].trim()
  }
  if (v.smtp_port?.trim()) out.smtp_port = Number(v.smtp_port)
  if (v.imap_port?.trim()) out.imap_port = Number(v.imap_port)
  out.smtp_encryption = (v.smtp_encryption || "ssl") as EmailEncryption
  out.imap_encryption = (v.imap_encryption || "ssl") as EmailEncryption
  return out
}

function CheckResult({ result }: { result: EmailServerCheck }) {
  const t = useT()
  return (
    <ul className="space-y-1 rounded-xl border border-border p-3 text-sm" aria-live="polite">
      {(["smtp", "imap"] as const).map((k) => (
        <li key={k} className="flex items-start gap-2">
          {result[k].ok ? <CheckCircle2 className="mt-0.5 size-4 shrink-0 text-success" /> : <XCircle className="mt-0.5 size-4 shrink-0 text-danger" />}
          <span>
            <span className="font-medium">{k === "smtp" ? t("Sending (SMTP)") : t("Receiving (IMAP)")}: </span>
            <span className={result[k].ok ? "text-muted" : "text-danger"}>{result[k].ok ? t("Works") : t(result[k].error ?? "Failed")}</span>
          </span>
        </li>
      ))}
    </ul>
  )
}

/** Host, port, security, user name and password of one server. */
function ServerFields({ kind, v, set, saved }: { kind: "smtp" | "imap"; v: Values; set: (k: string, value: string) => void; saved?: ChannelConnection["credentials"] }) {
  const t = useT()
  const id = (k: string) => `em-${kind}-${k}`
  const key = (k: string) => `${kind}_${k}`
  return (
    <fieldset className="space-y-3 rounded-xl border border-border p-3">
      <legend className="px-1 text-sm font-medium">{kind === "smtp" ? t("Sending (SMTP)") : t("Receiving (IMAP)")}</legend>
      <div className="grid gap-3 sm:grid-cols-[1fr_96px_150px]">
        <Field label="Server" htmlFor={id("host")} required={!saved}>
          <Input id={id("host")} spellCheck={false} autoComplete="off" placeholder={kind === "smtp" ? "smtp.example.com" : "imap.example.com"} value={v[key("host")] ?? ""} onChange={(e) => set(key("host"), e.target.value)} />
        </Field>
        <Field label="Port" htmlFor={id("port")} required={!saved}>
          <Input id={id("port")} inputMode="numeric" placeholder={kind === "smtp" ? "465" : "993"} value={v[key("port")] ?? ""} onChange={(e) => set(key("port"), e.target.value.replace(/\D/g, ""))} />
        </Field>
        <Field label="Security" htmlFor={id("enc")}>
          <Select id={id("enc")} value={v[key("encryption")] || "ssl"} onChange={(e) => set(key("encryption"), e.target.value)}>
            {SECURITY.map((s) => (
              <option key={s.value} value={s.value}>
                {s.label}
              </option>
            ))}
          </Select>
        </Field>
      </div>
      <div className="grid gap-3 sm:grid-cols-2">
        <Field label="User name" htmlFor={id("user")} hint="Empty: the email address.">
          <Input id={id("user")} spellCheck={false} autoComplete="off" value={v[key("username")] ?? ""} onChange={(e) => set(key("username"), e.target.value)} />
        </Field>
        <Field label={saved ? "New password" : "Password"} htmlFor={id("pass")} required={!saved} hint={saved ? "Empty: keep the saved one." : undefined}>
          <Input
            id={id("pass")}
            type="password"
            autoComplete="new-password"
            placeholder={saved?.[`${kind}_password` as const] ?? undefined}
            value={v[key("password")] ?? ""}
            onChange={(e) => set(key("password"), e.target.value)}
          />
        </Field>
      </div>
    </fieldset>
  )
}

/** Connect a mailbox: customers' emails arrive in the inbox and answers go out from this address. */
export function EmailConnectDialog({ onClose }: { onClose: () => void }) {
  const [v, setV] = useState<Values>({ smtp_encryption: "ssl", imap_encryption: "ssl" })
  const [result, setResult] = useState<EmailServerCheck | null>(null)
  const set = (k: string, value: string) => {
    setV((old) => ({ ...old, [k]: value }))
    setResult(null)
  }
  const preset = (p: string) => {
    const s = PROVIDERS[p]
    if (!s) return
    setV((old) => ({ ...old, smtp_host: s.smtp[0], smtp_port: s.smtp[1], smtp_encryption: s.smtp[2], imap_host: s.imap[0], imap_port: s.imap[1], imap_encryption: s.imap[2] }))
    setResult(null)
  }
  const test = useMutate((b: EmailSettings) => emailChannelApi.test(b), { onSuccess: setResult })
  const connect = useMutate((b: EmailSettings) => channelsApi.connect({ type: "email", name: v.name?.trim() || undefined, ...b }), {
    success: "Mailbox connected. New email arrives in the inbox within a few minutes.",
    invalidate: [["channels"], ["inbox-summary"]],
    onSuccess: onClose,
  })
  const ready = ["email", "smtp_host", "smtp_port", "smtp_password", "imap_host", "imap_port", "imap_password"].every((k) => v[k]?.trim())
  return (
    <Dialog open onClose={onClose} title="Connect a mailbox" size="lg">
      <form
        className="space-y-4"
        autoComplete="off"
        onSubmit={(e) => {
          e.preventDefault()
          if (ready) connect.mutate(body(v))
        }}
      >
        <p className="text-sm text-muted">
          <T>{"Customers' emails arrive in the inbox and your answers go out from this address, in the same thread. Gmail and Outlook need IMAP switched on and an app password when two-step sign-in is on."}</T>
        </p>
        <div className="grid gap-3 sm:grid-cols-2">
          <Field label="Email address" htmlFor="em-email" required>
            <Input id="em-email" type="email" autoComplete="off" placeholder="support@yourshop.com" value={v.email ?? ""} onChange={(e) => set("email", e.target.value)} data-autofocus />
          </Field>
          <Field label="Sender name" htmlFor="em-from" hint="Shown to customers. Optional.">
            <Input id="em-from" maxLength={100} value={v.from_name ?? ""} onChange={(e) => set("from_name", e.target.value)} />
          </Field>
        </div>
        <Field label="Provider" htmlFor="em-provider" hint="Fills in the servers. Choose other for any mail host.">
          <Select id="em-provider" defaultValue="" onChange={(e) => preset(e.target.value)}>
            <option value="">Other</option>
            {Object.entries(PROVIDERS).map(([k, p]) => (
              <option key={k} value={k}>
                {p.label}
              </option>
            ))}
          </Select>
        </Field>
        <ServerFields kind="smtp" v={v} set={set} />
        <ServerFields kind="imap" v={v} set={set} />
        <Field label="Name in this workspace" htmlFor="em-name" hint="Optional. Helps when you connect more than one.">
          <Input id="em-name" maxLength={100} value={v.name ?? ""} onChange={(e) => set("name", e.target.value)} />
        </Field>
        {result && <CheckResult result={result} />}
        <div className="flex flex-wrap justify-end gap-2">
          <Button variant="ghost" onClick={onClose}>
            Cancel
          </Button>
          <Button variant="outline" disabled={!ready} loading={test.isPending} onClick={() => test.mutate(body(v))}>
            <PlugZap /> Test connection
          </Button>
          <Button type="submit" disabled={!ready} loading={connect.isPending}>
            Connect
          </Button>
        </div>
      </form>
    </Dialog>
  )
}

/** Rename a mailbox or change its servers; empty password fields keep the saved ones. The address itself can't change. */
export function EmailEditDialog({ c, onClose }: { c: ChannelConnection; onClose: () => void }) {
  const cr = c.credentials ?? {}
  const [v, setV] = useState<Values>({
    name: c.name,
    from_name: cr.from_name ?? "",
    smtp_host: cr.smtp_host ?? "",
    smtp_port: cr.smtp_port ?? "",
    smtp_encryption: cr.smtp_encryption ?? "ssl",
    smtp_username: cr.smtp_username ?? "",
    imap_host: cr.imap_host ?? "",
    imap_port: cr.imap_port ?? "",
    imap_encryption: cr.imap_encryption ?? "ssl",
    imap_username: cr.imap_username ?? "",
  })
  const [result, setResult] = useState<EmailServerCheck | null>(null)
  const set = (k: string, value: string) => {
    setV((old) => ({ ...old, [k]: value }))
    setResult(null)
  }
  const changed = (b: EmailSettings): EmailSettings => {
    // Only what differs from the saved settings is sent: any change makes the server check the mailbox again.
    const out: EmailSettings = {}
    for (const [k, val] of Object.entries(b) as [keyof EmailSettings, string | number][]) {
      if (k === "email") continue
      if (String(val) !== String(cr[k as keyof typeof cr] ?? "")) (out as Record<string, string | number>)[k] = val
    }
    return out
  }
  const test = useMutate((b: EmailSettings) => emailChannelApi.test({ ...b, email: c.external_id, connection_id: c.id }), { onSuccess: setResult })
  const save = useMutate((b: EmailSettings) => channelsApi.update(c.id, { name: v.name.trim(), ...changed(b) }), {
    success: "Saved",
    invalidate: [["channels"], ["inbox-summary"]],
    onSuccess: onClose,
  })
  return (
    <Dialog open onClose={onClose} title="Edit mailbox" description={c.external_id} size="lg">
      <form
        className="space-y-4"
        autoComplete="off"
        onSubmit={(e) => {
          e.preventDefault()
          if (v.name?.trim()) save.mutate(body(v))
        }}
      >
        <div className="grid gap-3 sm:grid-cols-2">
          <Field label="Name in this workspace" htmlFor="ed-em-name" required>
            <Input id="ed-em-name" maxLength={100} value={v.name ?? ""} onChange={(e) => set("name", e.target.value)} data-autofocus />
          </Field>
          <Field label="Sender name" htmlFor="ed-em-from">
            <Input id="ed-em-from" maxLength={100} value={v.from_name ?? ""} onChange={(e) => set("from_name", e.target.value)} />
          </Field>
        </div>
        <ServerFields kind="smtp" v={v} set={set} saved={cr} />
        <ServerFields kind="imap" v={v} set={set} saved={cr} />
        {result && <CheckResult result={result} />}
        <div className="flex flex-wrap justify-end gap-2">
          <Button variant="ghost" onClick={onClose}>
            Cancel
          </Button>
          <Button variant="outline" loading={test.isPending} onClick={() => test.mutate(body(v))}>
            <PlugZap /> Test connection
          </Button>
          <Button type="submit" loading={save.isPending} disabled={!v.name?.trim()}>
            Save
          </Button>
        </div>
      </form>
    </Dialog>
  )
}
