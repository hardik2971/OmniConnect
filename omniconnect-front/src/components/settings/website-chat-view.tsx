"use client"

import { useEffect, useRef, useState } from "react"
import { Code2, Globe, MoreHorizontal, Pencil, Plus, Trash2, Upload } from "lucide-react"
import { toast } from "sonner"
import { chatWidgetsApi, type ChatWidgetBody } from "@/api/chat-widgets.api"
import { uploadsApi } from "@/api/inbox.api"
import { Button } from "@/components/ui/button"
import { Dialog } from "@/components/ui/dialog"
import { Field, Input, Select, Textarea } from "@/components/ui/input"
import { Menu } from "@/components/ui/menu"
import { Switch } from "@/components/ui/switch"
import { Tabs } from "@/components/ui/tabs"
import { ChipInput } from "@/components/shared/chip-input"
import { confirm } from "@/components/shared/confirm"
import { CopyButton } from "@/components/shared/copy-button"
import { DataTable } from "@/components/shared/data-table"
import { PageHeader } from "@/components/shared/page-header"
import { useList } from "@/hooks/use-list"
import { useMutate } from "@/hooks/use-mutate"
import { env } from "@/lib/env"
import { errorMessage } from "@/lib/http"
import { T, useT } from "@/lib/i18n"
import { cn, formatNumber } from "@/lib/utils"
import type { AskField, ChatWidget, ChatWidgetSettings } from "@/types/chat-widget"

const DEFAULTS: ChatWidgetSettings = {
  avatar_url: null,
  icon_url: null,
  shape: "circle",
  position: "right",
  button_text: "Chat with us",
  accent_color: "#0E7C66",
  title: "Hi there",
  subtitle: "Ask us anything. We usually reply within a few minutes.",
  ask_name: "off",
  ask_email: "off",
  ask_phone: "off",
  allow_files: true,
}

const SHAPES: { value: ChatWidgetSettings["shape"]; label: string; className: string }[] = [
  { value: "circle", label: "Circle", className: "size-8 rounded-full" },
  { value: "rounded", label: "Rounded", className: "size-8 rounded-[10px]" },
  { value: "square", label: "Square", className: "size-8 rounded-[2px]" },
  { value: "pill", label: "With text", className: "h-7 w-12 rounded-full" },
]

/** The real widget script, running in preview mode on a pretend website. */
function Preview({ settings, open, form }: { settings: ChatWidgetSettings; open: boolean; form: boolean }) {
  const t = useT()
  const frame = useRef<HTMLIFrameElement>(null)
  const [ready, setReady] = useState(0)
  useEffect(() => {
    const onMessage = (e: MessageEvent) => {
      if (e.source === frame.current?.contentWindow && (e.data as { type?: string })?.type === "omni-widget-ready") setReady((n) => n + 1)
    }
    window.addEventListener("message", onMessage)
    return () => window.removeEventListener("message", onMessage)
  }, [])
  useEffect(() => {
    if (ready) frame.current?.contentWindow?.postMessage({ type: "omni-widget-preview", config: { ...settings, is_open: true }, open, form }, "*")
  }, [ready, settings, open, form])
  const script = `${env.apiUrl.replace(/\/api\/v1\/?$/, "")}/widget/v1/loader.js`
  const line = (w: number, h = 10) => `<div style="height:${h}px;width:${w}%;background:#e6ebe9;border-radius:6px;margin:12px 0"></div>`
  return (
    <div className="overflow-hidden rounded-xl border border-border bg-white">
      <div className="flex items-center gap-1.5 border-b border-border bg-surface-2 px-3 py-2">
        <span className="size-2.5 rounded-full bg-border" />
        <span className="size-2.5 rounded-full bg-border" />
        <span className="size-2.5 rounded-full bg-border" />
        <span className="ml-2 text-xs text-muted">{t("Your website")}</span>
      </div>
      <iframe
        ref={frame}
        title={t("Preview of the chat")}
        sandbox="allow-scripts"
        className="h-[560px] w-full"
        srcDoc={`<!doctype html><body style="margin:0;padding:24px;background:#fff">${line(45, 22)}${line(90)}${line(80)}${line(86)}${line(60)}<script src="${script}" data-preview></script></body>`}
      />
    </div>
  )
}

/** A picture from the computer, or the address of one. */
function PictureField({ label, hint, value, onChange }: { label: string; hint: string; value: string | null; onChange: (v: string | null) => void }) {
  const input = useRef<HTMLInputElement>(null)
  const [busy, setBusy] = useState(false)
  const id = `pic-${label.toLowerCase().replace(/\W+/g, "-")}`
  return (
    <Field label={label} htmlFor={id} hint={hint}>
      <div className="flex gap-2">
        <div className="min-w-0 flex-1">
          <Input id={id} type="url" value={value ?? ""} placeholder="https://" maxLength={1024} onChange={(e) => onChange(e.target.value.trim() || null)} />
        </div>
        <Button variant="outline" loading={busy} onClick={() => input.current?.click()}>
          {!busy && <Upload />} Upload
        </Button>
        <input
          ref={input}
          type="file"
          hidden
          accept="image/png,image/jpeg"
          onChange={async (e) => {
            const f = e.target.files?.[0]
            e.target.value = ""
            if (!f) return
            setBusy(true)
            try {
              onChange((await uploadsApi.upload(f, "chat-widget")).url)
            } catch (err) {
              toast.error(errorMessage(err))
            } finally {
              setBusy(false)
            }
          }}
        />
      </div>
    </Field>
  )
}

function WidgetDialog({ widget, onClose, onCreated }: { widget: ChatWidget | null; onClose: () => void; onCreated: (w: ChatWidget) => void }) {
  const t = useT()
  const [name, setName] = useState(widget?.name ?? "")
  const [domains, setDomains] = useState<string[]>(widget?.allowed_domains ?? [])
  const [s, setS] = useState<ChatWidgetSettings>({ ...DEFAULTS, ...widget?.settings })
  const [view, setView] = useState<"button" | "window" | "form">("window")
  const set = (patch: Partial<ChatWidgetSettings>) => setS((x) => ({ ...x, ...patch }))
  const asks = s.ask_name !== "off" || s.ask_email !== "off" || s.ask_phone !== "off"
  const save = useMutate(
    () => {
      const body: ChatWidgetBody = { name: name.trim(), allowed_domains: domains, settings: s, is_active: widget?.is_active ?? true }
      return widget ? chatWidgetsApi.update(widget.id, body) : chatWidgetsApi.create(body)
    },
    {
      success: widget ? "Website chat saved" : "Website chat created",
      invalidate: [["chat-widgets"]],
      onSuccess: (w) => {
        onClose()
        if (!widget) onCreated(w)
      },
    },
  )
  const ask = (key: "ask_name" | "ask_email" | "ask_phone", label: string) => (
    <div className="flex items-center justify-between gap-3 py-2">
      <label htmlFor={key} className="text-sm">
        {t(label)}
      </label>
      <div className="w-36">
        <Select
          id={key}
          className="h-9"
          value={s[key]}
          onChange={(e) => {
            set({ [key]: e.target.value as AskField })
            if (e.target.value !== "off") setView("form")
          }}
        >
          <option value="off">Don&apos;t ask</option>
          <option value="optional">Optional</option>
          <option value="required">Required</option>
        </Select>
      </div>
    </div>
  )
  return (
    <Dialog
      open
      onClose={onClose}
      size="xl"
      className="sm:max-w-5xl"
      title={widget ? "Edit website chat" : "New website chat"}
      footer={
        <>
          <Button variant="ghost" onClick={onClose}>
            Cancel
          </Button>
          <Button loading={save.isPending} disabled={!name.trim() || !/^#[0-9a-f]{6}$/i.test(s.accent_color)} onClick={() => save.mutate(undefined)}>
            {widget ? "Save" : "Create"}
          </Button>
        </>
      }
    >
      <div className="grid grid-cols-1 gap-6 lg:grid-cols-[minmax(0,1fr)_420px]">
        <div className="space-y-5">
          <Field label="Name" required htmlFor="w-name" hint="Only your team sees this.">
            <Input id="w-name" value={name} maxLength={100} placeholder="Main website" onChange={(e) => setName(e.target.value)} />
          </Field>
          <Field label="Websites" hint="The chat works only on these and their subdomains. Leave empty to allow any website.">
            <ChipInput value={domains} onChange={setDomains} placeholder={t("yourshop.com, then Enter")} />
          </Field>
          <Field label="Button">
            <div className="grid grid-cols-2 gap-2 sm:grid-cols-4">
              {SHAPES.map((x) => (
                <button
                  key={x.value}
                  type="button"
                  aria-pressed={s.shape === x.value}
                  onClick={() => set({ shape: x.value })}
                  className={cn("flex h-20 flex-col items-center justify-center gap-2 rounded-xl border text-xs", s.shape === x.value ? "border-primary bg-primary-soft/50 font-medium" : "border-border hover:border-primary/40")}
                >
                  <span className={x.className} style={{ background: s.accent_color }} />
                  {t(x.label)}
                </button>
              ))}
            </div>
          </Field>
          <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <Field label="Colour" htmlFor="w-color" error={/^#[0-9a-f]{6}$/i.test(s.accent_color) ? undefined : "Use a code such as #0E7C66."}>
              <div className="flex gap-2">
                <input type="color" aria-label={t("Pick a colour")} value={/^#[0-9a-f]{6}$/i.test(s.accent_color) ? s.accent_color : "#0E7C66"} onChange={(e) => set({ accent_color: e.target.value })} className="h-10 w-12 shrink-0 cursor-pointer rounded-[10px] border border-border bg-surface p-1" />
                <Input id="w-color" value={s.accent_color} maxLength={7} onChange={(e) => set({ accent_color: e.target.value.trim() })} />
              </div>
            </Field>
            <Field label="Position" htmlFor="w-pos">
              <Select id="w-pos" value={s.position} onChange={(e) => set({ position: e.target.value as ChatWidgetSettings["position"] })}>
                <option value="right">Bottom right</option>
                <option value="left">Bottom left</option>
              </Select>
            </Field>
          </div>
          {s.shape === "pill" && (
            <Field label="Button text" htmlFor="w-btn">
              <Input id="w-btn" value={s.button_text ?? ""} maxLength={40} onChange={(e) => set({ button_text: e.target.value })} />
            </Field>
          )}
          <Field label="Title" htmlFor="w-title">
            <Input id="w-title" value={s.title ?? ""} maxLength={60} onChange={(e) => set({ title: e.target.value })} />
          </Field>
          <Field label="Welcome text" htmlFor="w-sub" hint="Outside your business hours, visitors read that you're away instead.">
            <Textarea id="w-sub" className="min-h-16" value={s.subtitle ?? ""} maxLength={160} onChange={(e) => set({ subtitle: e.target.value })} />
          </Field>
          <PictureField label="Logo or photo" hint="Shown at the top of the chat. JPG or PNG." value={s.avatar_url} onChange={(avatar_url) => set({ avatar_url })} />
          <PictureField label="Button icon" hint="Replaces the speech bubble. JPG or PNG." value={s.icon_url} onChange={(icon_url) => set({ icon_url })} />
          <div>
            <p className="text-[13px] font-medium">{t("Ask before the chat starts")}</p>
            <div className="mt-1 divide-y divide-border">
              {ask("ask_name", "Name")}
              {ask("ask_email", "Email")}
              {ask("ask_phone", "Phone number")}
            </div>
            {s.ask_phone !== "off" && <p className="mt-1 text-xs text-muted">{t("The number is saved on the contact as a detail, because nobody has checked that it's theirs.")}</p>}
          </div>
          <div className="flex items-start justify-between gap-4">
            <div>
              <p className="text-sm font-medium">{t("Visitors can send files")}</p>
              <p className="text-[13px] text-muted">{t("Pictures and documents up to 10 MB.")}</p>
            </div>
            <Switch label={t("Visitors can send files")} checked={s.allow_files} onCheckedChange={(allow_files) => set({ allow_files })} />
          </div>
        </div>
        <div className="space-y-3 lg:sticky lg:top-0 lg:self-start">
          <Tabs<typeof view>
            size="sm"
            value={view}
            onChange={setView}
            items={[
              { value: "button", label: "Button" },
              { value: "window", label: "Chat" },
              ...(asks ? [{ value: "form" as const, label: "Questions" }] : []),
            ]}
          />
          <Preview settings={s} open={view !== "button"} form={view === "form" && asks} />
        </div>
      </div>
    </Dialog>
  )
}

function InstallDialog({ widget, onClose }: { widget: ChatWidget; onClose: () => void }) {
  const t = useT()
  return (
    <Dialog open onClose={onClose} title="Add the chat to your website" description={widget.name} footer={<Button onClick={onClose}>Done</Button>}>
      <ol className="list-decimal space-y-1.5 pl-5 text-sm">
        <li>{t("Copy this code.")}</li>
        <li>
          {t("Paste it just before")} <code className="rounded bg-surface-2 px-1">&lt;/body&gt;</code> {t("on every page that should have the chat. Most website builders have a box for this, often called “custom code” or “footer scripts”.")}
        </li>
        <li>{t("Open your website and send a test message. It appears in your team inbox.")}</li>
      </ol>
      <pre className="mt-4 whitespace-pre-wrap break-all rounded-xl bg-surface-2 p-3 font-mono text-xs">{widget.embed_code}</pre>
      <div className="mt-3">
        <CopyButton value={widget.embed_code} label="Copy code" />
      </div>
      {!widget.is_active && <p className="mt-4 rounded-xl bg-warning-soft px-4 py-3 text-sm text-warning">{t("This chat is switched off, so it won't show on your website yet.")}</p>}
    </Dialog>
  )
}

export function WebsiteChatView() {
  const t = useT()
  const list = useList<ChatWidget>(["chat-widgets"], (p) => chatWidgetsApi.list(p))
  const [dialog, setDialog] = useState<{ kind: "edit" | "install"; widget: ChatWidget | null } | null>(null)
  const toggle = useMutate((w: ChatWidget) => chatWidgetsApi.update(w.id, { is_active: !w.is_active }), { success: (w) => (w.is_active ? "The chat is on" : "The chat is off"), invalidate: [["chat-widgets"]] })
  const remove = useMutate((id: string) => chatWidgetsApi.remove(id), { success: "Website chat deleted", invalidate: [["chat-widgets"]] })
  const create = (
    <Button size="sm" onClick={() => setDialog({ kind: "edit", widget: null })}>
      <Plus /> New website chat
    </Button>
  )
  return (
    <>
      <PageHeader title="Website chat" description="A chat button for your website. Visitors' messages arrive in your team inbox." />
      <DataTable<ChatWidget>
        rows={list.items}
        rowKey={(w) => w.id}
        loading={list.isLoading}
        fetching={list.isFetching}
        error={list.error}
        onRetry={() => list.refetch()}
        pagination={list.pagination}
        onPageChange={list.setPage}
        search={list.search}
        onSearch={list.setSearch}
        searchPlaceholder="Search website chats"
        onRowClick={(widget) => setDialog({ kind: "edit", widget })}
        toolbar={create}
        empty={{ icon: <Globe />, title: list.search ? "No website chat matches" : "No website chat yet", description: "Create one, choose how it looks, and paste one line of code into your website.", action: create }}
        columns={[
          { key: "name", header: "Name", cell: (w) => <span className="font-medium">{w.name}</span> },
          { key: "sites", header: "Websites", hideOnMobile: true, cell: (w) => <span className="text-muted">{w.allowed_domains.join(", ") || t("Any website")}</span> },
          { key: "chats", header: "Chats", hideOnMobile: true, cell: (w) => <span className="tabular-nums">{formatNumber(w.chats_count)}</span> },
          {
            key: "on",
            header: "On",
            className: "w-20",
            cell: (w) => (
              <span onClick={(e) => e.stopPropagation()}>
                <Switch label={t("{name} is on", { name: w.name })} checked={w.is_active} onCheckedChange={() => toggle.mutate(w)} />
              </span>
            ),
          },
          {
            key: "actions",
            header: <span className="sr-only"><T>Actions</T></span>,
            className: "w-12 text-right",
            cell: (w) => (
              <div onClick={(e) => e.stopPropagation()}>
                <Menu
                  portal
                  trigger={(p) => (
                    <Button variant="ghost" size="icon-sm" aria-label={t("Actions for {name}", { name: w.name })} {...p}>
                      <MoreHorizontal />
                    </Button>
                  )}
                  items={[
                    { label: "Get the code", icon: <Code2 />, onSelect: () => setDialog({ kind: "install", widget: w }) },
                    { label: "Edit", icon: <Pencil />, onSelect: () => setDialog({ kind: "edit", widget: w }) },
                    {
                      label: "Delete",
                      icon: <Trash2 />,
                      danger: true,
                      onSelect: async () => {
                        if (await confirm({ title: t("Delete “{name}”?", { name: w.name }), description: "The button disappears from your website and visitors can't continue their chats. Chats you already have stay in the inbox.", danger: true, confirmLabel: "Delete" })) remove.mutate(w.id)
                      },
                    },
                  ]}
                />
              </div>
            ),
          },
        ]}
      />
      {dialog?.kind === "edit" && <WidgetDialog widget={dialog.widget} onClose={() => setDialog(null)} onCreated={(widget) => setDialog({ kind: "install", widget })} />}
      {dialog?.kind === "install" && dialog.widget && <InstallDialog widget={dialog.widget} onClose={() => setDialog(null)} />}
    </>
  )
}
