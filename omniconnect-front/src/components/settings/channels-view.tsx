"use client"

import { useState } from "react"
import Link from "next/link"
import { useQuery } from "@tanstack/react-query"
import { ExternalLink, MoreHorizontal, Pencil, Plus, RefreshCw, Settings2, Unplug } from "lucide-react"
import { channelsApi, accountsApi, type ChannelConnection, type ConnectChannelBody, type OutsideChannel, type UpdateChannelBody } from "@/api/channels.api"
import { emailChannelApi } from "@/api/email.api"
import { Badge, StatusBadge } from "@/components/ui/badge"
import { Button, buttonClass } from "@/components/ui/button"
import { Card } from "@/components/ui/card"
import { Dialog } from "@/components/ui/dialog"
import { Field, Input, Select } from "@/components/ui/input"
import { Menu } from "@/components/ui/menu"
import { Skeleton } from "@/components/ui/skeleton"
import { Switch } from "@/components/ui/switch"
import { MetaAccountCard } from "@/components/connectors/meta-account"
import { EmailConnectDialog, EmailEditDialog } from "@/components/settings/email-channel-dialog"
import { EXOTEL_REGIONS, EXOTEL_SETTINGS, ExotelConnectFields, ExotelDltFields, ExotelRegion, ExotelSetup } from "@/components/settings/exotel-sms"
import { confirm } from "@/components/shared/confirm"
import { CopyButton } from "@/components/shared/copy-button"
import { PageHeader } from "@/components/shared/page-header"
import { ErrorState } from "@/components/shared/states"
import { useConnectedAccount } from "@/hooks/use-connected-account"
import { useMutate } from "@/hooks/use-mutate"
import { CHANNELS } from "@/lib/channels"
import { T, useT } from "@/lib/i18n"
import { timeAgo } from "@/lib/utils"

const OUTSIDE: { type: OutsideChannel; description: string }[] = [
  { type: "telegram", description: "Customers write to your Telegram bot." },
  { type: "sms", description: "Text messages to and from your Twilio or Exotel number." },
  { type: "messenger", description: "Messages sent to your Facebook Page." },
  { type: "instagram", description: "Direct messages to your Instagram business account." },
  { type: "email", description: "Email to your support address, with answers in the same thread." },
]

function Tile({ type }: { type: keyof typeof CHANNELS }) {
  const Icon = CHANNELS[type].icon
  return (
    <span className="flex size-10 shrink-0 items-center justify-center rounded-xl bg-primary-soft text-primary" aria-hidden>
      <Icon className="size-5" />
    </span>
  )
}

function ConnectDialog({ type, onClose }: { type: OutsideChannel; onClose: () => void }) {
  const t = useT()
  const meta = type === "messenger" || type === "instagram"
  const [v, setV] = useState<Record<string, string>>({})
  const pages = useQuery({ queryKey: ["connected-accounts", "meta-pages"], queryFn: accountsApi.metaPages, enabled: meta })
  const usable = (pages.data ?? []).filter((p) => type === "messenger" || p.instagram)
  const exotel = type === "sms" && v.provider === "exotel"
  // Exotel can't be told our address: after connecting, the dialog shows where to paste it.
  const [connected, setConnected] = useState<ChannelConnection | null>(null)
  const connect = useMutate((body: ConnectChannelBody) => channelsApi.connect(body), {
    success: "Channel connected. New messages arrive in the inbox.",
    invalidate: [["channels"], ["inbox-summary"]],
    onSuccess: (c) => (c.details.provider === "exotel" ? setConnected(c) : onClose()),
  })
  if (connected)
    return (
      <Dialog open onClose={onClose} title={t("Connect {channel}", { channel: CHANNELS[type].label })}>
        <div className="space-y-4">
          <p className="text-sm text-muted">
            <T>Your ExoPhone is connected and can send SMS now. One step is left to receive SMS.</T>
          </p>
          <ExotelSetup c={connected} />
          <div className="flex justify-end">
            <Button onClick={onClose}>Done</Button>
          </div>
        </div>
      </Dialog>
    )
  const field = (key: string, label: string, props: { hint?: string; placeholder?: string; secret?: boolean } = {}) => (
    <Field label={label} htmlFor={`ch-${key}`} hint={props.hint} required>
      <Input
        id={`ch-${key}`}
        type={props.secret ? "password" : "text"}
        autoComplete={props.secret ? "new-password" : "off"}
        spellCheck={false}
        placeholder={props.placeholder}
        value={v[key] ?? ""}
        onChange={(e) => setV({ ...v, [key]: e.target.value })}
      />
    </Field>
  )
  const needed = {
    telegram: ["bot_token"],
    sms: exotel ? ["api_key", "api_token", "account_sid", "phone_number"] : ["account_sid", "auth_token", "phone_number"],
    messenger: ["page_id"],
    instagram: ["page_id"],
    email: [] as string[],
  }[type]
  const ready = needed.every((k) => v[k]?.trim())
  const extra = exotel
    ? { provider: "exotel" as const, subdomain: v.subdomain || EXOTEL_REGIONS[0].value, ...Object.fromEntries(EXOTEL_SETTINGS.filter((k) => v[k]?.trim()).map((k) => [k, v[k].trim()])) }
    : {}
  return (
    <Dialog open onClose={onClose} title={t("Connect {channel}", { channel: CHANNELS[type].label })}>
      <form
        className="space-y-4"
        autoComplete="off"
        onSubmit={(e) => {
          e.preventDefault()
          if (ready) connect.mutate({ type, name: v.name?.trim() || undefined, ...Object.fromEntries(needed.map((k) => [k, v[k].trim()])), ...extra })
        }}
      >
        {type === "telegram" && (
          <>
            <ol className="list-decimal space-y-1 pl-5 text-sm text-muted">
              <li>
                <T>Open Telegram and write to @BotFather.</T>
              </li>
              <li>
                <T>Send /newbot and choose a name. Or send /token for a bot you already have.</T>
              </li>
              <li>
                <T>Paste the token it gives you here.</T>
              </li>
            </ol>
            {field("bot_token", "Bot token", { placeholder: "123456789:AA…", secret: true })}
          </>
        )}
        {type === "sms" && (
          <Field label="Provider" htmlFor="ch-provider" hint="The company your SMS number is with.">
            <Select id="ch-provider" value={v.provider ?? "twilio"} onChange={(e) => setV({ ...v, provider: e.target.value })}>
              <option value="twilio">Twilio</option>
              <option value="exotel">Exotel</option>
            </Select>
          </Field>
        )}
        {exotel && <ExotelConnectFields v={v} set={(key, value) => setV({ ...v, [key]: value })} />}
        {type === "sms" && !exotel && (
          <>
            <p className="text-sm text-muted">
              <T>You need your own Twilio account with a number that can send SMS. Twilio bills you for every message. You find the account SID and the auth token on the first page of the Twilio console.</T>
            </p>
            {field("account_sid", "Account SID", { placeholder: "AC…" })}
            {field("auth_token", "Auth token", { secret: true })}
            {field("phone_number", "Phone number", { placeholder: "+14155550123", hint: "With the country code." })}
          </>
        )}
        {meta &&
          (pages.isLoading ? (
            <Skeleton className="h-16" />
          ) : pages.error ? (
            <ErrorState error={pages.error} onRetry={() => pages.refetch()} className="py-4" />
          ) : usable.length === 0 ? (
            <p className="text-sm text-muted">
              {type === "messenger" ? (
                <T>None of your Facebook Pages was allowed. Sign in with Facebook again and tick the Page.</T>
              ) : (
                <T>None of the Pages you allowed has an Instagram business account linked to it. Link one in the settings of the Page, then sign in with Facebook again.</T>
              )}
            </p>
          ) : (
            <Field label={type === "messenger" ? "Facebook Page" : "Instagram account"} htmlFor="ch-page" required>
              <Select id="ch-page" value={v.page_id ?? ""} onChange={(e) => setV({ ...v, page_id: e.target.value })}>
                <option value="">Choose…</option>
                {usable.map((p) => (
                  <option key={p.id} value={p.id}>
                    {type === "messenger" ? p.name : `@${p.instagram?.username ?? p.name}`}
                  </option>
                ))}
              </Select>
            </Field>
          ))}
        <Field label="Name in this workspace" htmlFor="ch-name" hint="Optional. Helps when you connect more than one.">
          <Input id="ch-name" maxLength={100} value={v.name ?? ""} onChange={(e) => setV({ ...v, name: e.target.value })} />
        </Field>
        <div className="flex justify-end gap-2">
          <Button variant="ghost" onClick={onClose}>
            Cancel
          </Button>
          <Button type="submit" disabled={!ready} loading={connect.isPending}>
            Connect
          </Button>
        </div>
      </form>
    </Dialog>
  )
}

/** Keys a saved channel can replace; empty fields keep the saved value. */
type KeyField = { key: "bot_token" | "account_sid" | "auth_token" | "api_key" | "api_token"; label: string; secret?: boolean }

const KEYS: Partial<Record<OutsideChannel, KeyField[]>> = {
  telegram: [{ key: "bot_token", label: "New bot token", secret: true }],
  sms: [
    { key: "account_sid", label: "Account SID" },
    { key: "auth_token", label: "New auth token", secret: true },
  ],
}

const EXOTEL_KEYS: KeyField[] = [
  { key: "api_key", label: "New API key" },
  { key: "api_token", label: "New API token", secret: true },
  { key: "account_sid", label: "Account SID" },
]

function EditDialog({ c, onClose }: { c: ChannelConnection; onClose: () => void }) {
  const t = useT()
  const exotel = c.type === "sms" && c.details.provider === "exotel"
  const [v, setV] = useState<Record<string, string>>(() => ({
    name: c.name,
    ...(exotel ? { subdomain: c.credentials.subdomain ?? EXOTEL_REGIONS[0].value, ...Object.fromEntries(EXOTEL_SETTINGS.map((k) => [k, c.details[k] ?? ""])) } : {}),
  }))
  const save = useMutate((body: UpdateChannelBody) => channelsApi.update(c.id, body), { success: "Saved", invalidate: [["channels"], ["inbox-summary"]], onSuccess: onClose })
  const keys = exotel ? EXOTEL_KEYS : (KEYS[c.type] ?? [])
  // Exotel: the region is sent when changed (it is checked like a key); the DLT settings always (empty clears).
  const exotelBody = exotel
    ? { ...(v.subdomain !== c.credentials.subdomain ? { subdomain: v.subdomain } : {}), ...Object.fromEntries(EXOTEL_SETTINGS.map((k) => [k, v[k]?.trim() ?? ""])) }
    : {}
  return (
    <Dialog open onClose={onClose} title="Edit channel">
      <form
        className="space-y-4"
        autoComplete="off"
        onSubmit={(e) => {
          e.preventDefault()
          if (!v.name?.trim()) return
          save.mutate({ name: v.name.trim(), ...Object.fromEntries(keys.filter((k) => v[k.key]?.trim()).map((k) => [k.key, v[k.key].trim()])), ...exotelBody })
        }}
      >
        <Field label="Name in this workspace" htmlFor="ed-name" required>
          <Input id="ed-name" maxLength={100} value={v.name ?? ""} onChange={(e) => setV({ ...v, name: e.target.value })} data-autofocus />
        </Field>
        {exotel && <ExotelSetup c={c} />}
        {c.webhook_url && !exotel && (
          <Field label="Webhook URL" htmlFor="ed-hook" hint="We register this address for you. Shown here for checking.">
            <div className="flex gap-2">
              <Input id="ed-hook" readOnly value={c.webhook_url} className="font-mono text-xs" />
              <CopyButton value={c.webhook_url} />
            </div>
          </Field>
        )}
        {keys.length > 0 && (
          <div className="space-y-3 rounded-xl border border-border p-3">
            <p className="text-sm text-muted">{t("Replace the keys only if they changed. They are checked and the webhook is registered again.")}</p>
            {keys.map((k) => (
              <Field key={k.key} label={k.label} htmlFor={`ed-${k.key}`}>
                <Input
                  id={`ed-${k.key}`}
                  type={k.secret ? "password" : "text"}
                  autoComplete={k.secret ? "new-password" : "off"}
                  spellCheck={false}
                  placeholder={c.credentials?.[k.key] ?? undefined}
                  value={v[k.key] ?? ""}
                  onChange={(e) => setV({ ...v, [k.key]: e.target.value })}
                />
              </Field>
            ))}
            {exotel && <ExotelRegion id="ed-subdomain" value={v.subdomain ?? EXOTEL_REGIONS[0].value} onChange={(x) => setV({ ...v, subdomain: x })} />}
          </div>
        )}
        {exotel && <ExotelDltFields prefix="ed" v={v} set={(key, value) => setV({ ...v, [key]: value })} />}
        <div className="flex justify-end gap-2">
          <Button variant="ghost" onClick={onClose}>
            Cancel
          </Button>
          <Button type="submit" loading={save.isPending} disabled={!v.name?.trim()}>
            Save
          </Button>
        </div>
      </form>
    </Dialog>
  )
}

function ConnectionRow({ c }: { c: ChannelConnection }) {
  const t = useT()
  const [editing, setEditing] = useState(false)
  const inv = { invalidate: [["channels"], ["inbox-summary"]] }
  const toggle = useMutate((on: boolean) => channelsApi.update(c.id, { is_enabled: on }), { success: (r) => (r.is_enabled ? "Channel switched on" : "Channel switched off"), ...inv })
  const remove = useMutate(() => channelsApi.remove(c.id), { success: "Channel disconnected", ...inv })
  const handle = c.details.username ? `@${c.details.username}` : (c.details.phone_number ?? c.details.page_name ?? c.details.email)
  const enabled = c.is_enabled !== false
  const isEmail = c.type === "email"
  const checkMail = useMutate(() => emailChannelApi.sync(c.id), { success: (r) => (r.stored ? t("{count} new emails", { count: r.stored }) : t("No new email")), ...inv })
  return (
    <li className="flex items-center gap-3 py-3">
      <div className="min-w-0 flex-1 text-sm">
        <p className="truncate font-medium">
          {c.name}
          {handle && handle !== c.name && <span className="ml-2 font-normal text-muted">{handle}</span>}
          {c.details.provider === "exotel" && <span className="ml-2 font-normal text-muted">Exotel</span>}
          {!enabled && (
            <Badge tone="warning" className="ml-2">
              <T>Off</T>
            </Badge>
          )}
        </p>
        <p className={c.last_error ? "text-danger" : "text-muted"}>
          {c.last_error
            ? t(c.last_error)
            : !enabled
              ? isEmail
                ? t("The mailbox isn't read and nothing is sent. Email waiting on the server comes in when you switch it on.")
                : t("Messages still arrive, but nothing is sent and no automation answers.")
              : isEmail && c.last_checked_at
                ? t("Mailbox checked {time}", { time: timeAgo(c.last_checked_at) })
                : c.last_inbound_at
                ? t("Last message {time}", { time: timeAgo(c.last_inbound_at) })
                : t("No messages yet")}
        </p>
      </div>
      {c.details.link && (
        <a href={c.details.link} target="_blank" rel="noreferrer" className={buttonClass("ghost", "icon-sm")} aria-label={t("Open {name}", { name: c.name })}>
          <ExternalLink />
        </a>
      )}
      <Switch label={enabled ? t("Switch off {name}", { name: c.name }) : t("Switch on {name}", { name: c.name })} checked={enabled} disabled={toggle.isPending} onCheckedChange={(on) => toggle.mutate(on)} />
      <Menu
        portal
        trigger={(p) => (
          <Button variant="ghost" size="icon-sm" aria-label={t("Actions for {name}", { name: c.name })} loading={remove.isPending} {...p}>
            <MoreHorizontal />
          </Button>
        )}
        items={[
          { label: "Edit", icon: <Pencil />, onSelect: () => setEditing(true) },
          { label: "Check for new email", icon: <RefreshCw />, hidden: !isEmail || !enabled, onSelect: () => checkMail.mutate(undefined) },
          {
            label: "Disconnect",
            icon: <Unplug />,
            danger: true,
            onSelect: async () => {
              if (await confirm({ title: t("Disconnect {name}?", { name: c.name }), description: "New messages stop arriving and you can't answer here. The chats stay in the inbox.", danger: true, confirmLabel: "Disconnect" })) remove.mutate(undefined)
            },
          },
        ]}
      />
      {editing && (isEmail ? <EmailEditDialog c={c} onClose={() => setEditing(false)} /> : <EditDialog c={c} onClose={() => setEditing(false)} />)}
    </li>
  )
}

/** The main WhatsApp number on or off (this page is for administrators only). */
function WhatsappSwitch({ enabled }: { enabled: boolean }) {
  const t = useT()
  const toggle = useMutate((on: boolean) => channelsApi.setWhatsapp(on), {
    success: (r) => (r.is_enabled ? "WhatsApp switched on" : "WhatsApp switched off"),
    invalidate: [["channels"], ["inbox-summary"]],
  })
  const change = async (on: boolean) => {
    if (
      !on &&
      !(await confirm({
        title: t("Switch off WhatsApp?"),
        description: "Messages still arrive in the inbox, but nothing is sent on WhatsApp: replies, campaigns and chatbots stop until you switch it on again.",
        confirmLabel: "Switch off",
        danger: true,
      }))
    )
      return
    toggle.mutate(on)
  }
  return (
    <>
      {!enabled && <Badge tone="warning">{t("Off")}</Badge>}
      <Switch label={enabled ? t("Switch off WhatsApp") : t("Switch on WhatsApp")} checked={enabled} disabled={toggle.isPending} onCheckedChange={change} />
    </>
  )
}

export function ChannelsView() {
  const t = useT()
  const q = useQuery({ queryKey: ["channels"], queryFn: channelsApi.overview })
  const meta = useConnectedAccount("meta").account
  const [adding, setAdding] = useState<OutsideChannel | null>(null)
  const d = q.data
  return (
    <>
      <PageHeader title="Channels" description="Every place customers can write to you. All chats arrive in one inbox." />
      {q.isLoading ? (
        <div className="space-y-4">
          <Skeleton className="h-24" />
          <Skeleton className="h-24" />
        </div>
      ) : q.error || !d ? (
        <ErrorState error={q.error} onRetry={() => q.refetch()} />
      ) : (
        <div className="space-y-4">
          {(["whatsapp", "webchat"] as const).map((type) => {
            const on = type === "whatsapp" ? d.whatsapp.connected : d.website.active_widgets > 0
            return (
              <Card key={type} className="flex flex-wrap items-center gap-3 p-4">
                <Tile type={type} />
                <div className="min-w-0 flex-1 text-sm">
                  <h2 className="font-semibold">{t(CHANNELS[type].label)}</h2>
                  <p className="text-muted">
                    {type === "whatsapp" && on && d.whatsapp.is_enabled === false
                      ? t("Switched off. Messages still arrive, but nothing is sent on WhatsApp and no automation answers.")
                      : type === "whatsapp" ? (d.whatsapp.phone_number ? `+${d.whatsapp.phone_number.replace(/^\+/, "")}` : t("Your WhatsApp Business number.")) : t("A chat button on your website.")}
                  </p>
                </div>
                <StatusBadge status={on ? "connected" : "disconnected"} />
                {type === "whatsapp" && on && <WhatsappSwitch enabled={d.whatsapp.is_enabled !== false} />}
                <Link href={type === "whatsapp" ? "/settings/channel" : "/settings/website-chat"} className={buttonClass("outline", "sm")}>
                  <Settings2 /> <T>Set up</T>
                </Link>
              </Card>
            )
          })}
          <div className="pt-2">
            <MetaAccountCard why="Needed once for Messenger, Instagram, ads and social posts." />
          </div>
          {OUTSIDE.map(({ type, description }) => {
            const rows = d.connections.filter((c) => c.type === type)
            const isMeta = type === "messenger" || type === "instagram"
            return (
              <Card key={type} className="p-4">
                <div className="flex flex-wrap items-center gap-3">
                  <Tile type={type} />
                  <div className="min-w-0 flex-1 text-sm">
                    <h2 className="flex items-center gap-2 font-semibold">
                      {CHANNELS[type].label}
                      {rows.length > 0 && <Badge tone="success">{rows.length}</Badge>}
                    </h2>
                    <p className="text-muted">{t(isMeta && !meta?.connected ? "Sign in with Facebook above first." : description)}</p>
                  </div>
                  <Button variant="outline" size="sm" disabled={!d.available[type] || (isMeta && !meta?.connected)} onClick={() => setAdding(type)}>
                    <Plus /> {rows.length ? "Connect another" : "Connect"}
                  </Button>
                </div>
                {rows.length > 0 && (
                  <ul className="mt-3 divide-y divide-border border-t border-border">
                    {rows.map((c) => (
                      <ConnectionRow key={c.id} c={c} />
                    ))}
                  </ul>
                )}
              </Card>
            )
          })}
        </div>
      )}
      {adding && (adding === "email" ? <EmailConnectDialog onClose={() => setAdding(null)} /> : <ConnectDialog type={adding} onClose={() => setAdding(null)} />)}
    </>
  )
}
