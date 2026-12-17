"use client"

import { useEffect, useRef, useState } from "react"
import { useRouter, useSearchParams } from "next/navigation"
import { useQuery } from "@tanstack/react-query"
import { ArrowDown, ArrowUp, Heading, Image as ImageIcon, Minus, MousePointerClick, PanelBottom, Pilcrow, SendHorizontal, Trash2 } from "lucide-react"
import { emailTemplatesApi, type EmailBlock, type EmailBlockType, type EmailTemplateBody, type RenderedEmail } from "@/api/email.api"
import { conversationsApi } from "@/api/inbox.api"
import { Button } from "@/components/ui/button"
import { Card } from "@/components/ui/card"
import { Dialog } from "@/components/ui/dialog"
import { Field, Input, Select, Textarea } from "@/components/ui/input"
import { Skeleton } from "@/components/ui/skeleton"
import { PageHeader } from "@/components/shared/page-header"
import { ErrorState } from "@/components/shared/states"
import { useDebounce } from "@/hooks/use-debounce"
import { useMutate } from "@/hooks/use-mutate"
import { T, useT } from "@/lib/i18n"

type Row = EmailBlock & { key: string }
type Focus = { index: number; field: string } | "subject" | null

const PALETTE: { type: EmailBlockType; label: string; icon: React.ReactNode }[] = [
  { type: "title", label: "Title", icon: <Heading /> },
  { type: "text", label: "Text", icon: <Pilcrow /> },
  { type: "image", label: "Picture", icon: <ImageIcon /> },
  { type: "button", label: "Button", icon: <MousePointerClick /> },
  { type: "divider", label: "Divider", icon: <Minus /> },
  { type: "footer", label: "Footer", icon: <PanelBottom /> },
]

const LABELS: Record<EmailBlockType, string> = { title: "Title", text: "Text", image: "Picture", button: "Button", divider: "Divider", footer: "Footer" }

let seq = 0
const keyed = (b: EmailBlock): Row => ({ ...b, key: `b${++seq}` })

function blank(type: EmailBlockType): EmailBlock {
  switch (type) {
    case "image":
      return { type, url: "", alt: "" }
    case "button":
      return { type, label: "", url: "" }
    case "divider":
      return { type }
    default:
      return { type, text: "" }
  }
}

const strip = (rows: Row[]): EmailBlock[] =>
  rows.map((r) => {
    const b: Partial<Row> = { ...r }
    delete b.key
    return b as EmailBlock
  })

/** Sends the saved template, with sample values, to one address through a connected mailbox. */
function TestSendDialog({ id, onClose }: { id: string; onClose: () => void }) {
  const t = useT()
  const channels = useQuery({ queryKey: ["conversations", "start-channels"], queryFn: conversationsApi.startChannels })
  const mailboxes = (channels.data ?? []).filter((c) => c.channel === "email" && c.connection_id)
  const [connection, setConnection] = useState("")
  const [to, setTo] = useState("")
  const chosen = connection || mailboxes[0]?.connection_id || ""
  const send = useMutate(() => emailTemplatesApi.testSend(id, { connection_id: chosen, to: to.trim() }), { success: "Test email sent", onSuccess: onClose })
  return (
    <Dialog open onClose={onClose} title="Send a test email" description="Merge tags are filled in with sample values.">
      <form
        className="space-y-4"
        onSubmit={(e) => {
          e.preventDefault()
          if (chosen && to.trim()) send.mutate(undefined)
        }}
      >
        {channels.isSuccess && !mailboxes.length ? (
          <p className="rounded-lg bg-surface-2 px-3 py-2 text-sm text-muted">
            <T>Connect a mailbox in Settings, Channels to send email.</T>
          </p>
        ) : (
          <Field label="Send from" htmlFor="ts-from">
            <Select id="ts-from" value={chosen} onChange={(e) => setConnection(e.target.value)}>
              {mailboxes.map((m) => (
                <option key={m.key} value={m.connection_id!}>
                  {m.name}
                  {m.can_start ? "" : ` (${t(m.reason ?? "unavailable")})`}
                </option>
              ))}
            </Select>
          </Field>
        )}
        <Field label="Send to" htmlFor="ts-to" required>
          <Input id="ts-to" type="email" placeholder="you@example.com" value={to} onChange={(e) => setTo(e.target.value)} data-autofocus />
        </Field>
        <div className="flex justify-end gap-2">
          <Button variant="ghost" onClick={onClose}>
            Cancel
          </Button>
          <Button type="submit" loading={send.isPending} disabled={!chosen || !to.trim()}>
            Send test
          </Button>
        </div>
      </form>
    </Dialog>
  )
}

function BlockFields({ b, set, onFocus }: { b: Row; set: (patch: Partial<Row>) => void; onFocus: (field: string) => void }) {
  const id = (f: string) => `blk-${b.key}-${f}`
  switch (b.type) {
    case "title":
    case "footer":
    case "text":
      return (
        <Textarea
          id={id("text")}
          aria-label={LABELS[b.type]}
          rows={b.type === "text" ? 4 : 2}
          maxLength={b.type === "title" ? 300 : 5000}
          value={b.text}
          onFocus={() => onFocus("text")}
          onChange={(e) => set({ text: e.target.value })}
          placeholder={b.type === "title" ? "Hi {{first_name}}" : b.type === "footer" ? "Your business name and address" : "Write the message"}
        />
      )
    case "image":
      return (
        <div className="grid gap-2 sm:grid-cols-2">
          <Field label="Picture link (https)" htmlFor={id("url")} required>
            <Input id={id("url")} value={b.url} onChange={(e) => set({ url: e.target.value })} placeholder="https://…/banner.png" />
          </Field>
          <Field label="Description" htmlFor={id("alt")} hint="Shown when pictures are off.">
            <Input id={id("alt")} value={b.alt ?? ""} onChange={(e) => set({ alt: e.target.value })} />
          </Field>
          <Field label="Opens when clicked" htmlFor={id("link")} className="sm:col-span-2" hint="Optional.">
            <Input id={id("link")} value={b.link ?? ""} onFocus={() => onFocus("link")} onChange={(e) => set({ link: e.target.value })} placeholder="https://" />
          </Field>
        </div>
      )
    case "button":
      return (
        <div className="grid gap-2 sm:grid-cols-2">
          <Field label="Label" htmlFor={id("label")} required>
            <Input id={id("label")} maxLength={60} value={b.label} onFocus={() => onFocus("label")} onChange={(e) => set({ label: e.target.value })} placeholder="Track your order" />
          </Field>
          <Field label="Link" htmlFor={id("url")} required>
            <Input id={id("url")} value={b.url} onFocus={() => onFocus("url")} onChange={(e) => set({ url: e.target.value })} placeholder="https://" />
          </Field>
        </div>
      )
    default:
      return <hr className="border-border" />
  }
}

export function EmailTemplateEditor() {
  const t = useT()
  const router = useRouter()
  const id = useSearchParams().get("id")
  const existing = useQuery({ queryKey: ["email-templates", id], queryFn: () => emailTemplatesApi.get(id!), enabled: !!id })
  const tags = useQuery({ queryKey: ["email-templates", "merge-tags"], queryFn: emailTemplatesApi.mergeTags, staleTime: Infinity })
  const [name, setName] = useState("")
  const [subject, setSubject] = useState("")
  const [category, setCategory] = useState<"" | "marketing" | "utility">("")
  const [rows, setRows] = useState<Row[]>(() => [keyed({ type: "title", text: "Hi {{first_name}}" }), keyed({ type: "text", text: "" })])
  const [loadedId, setLoadedId] = useState<string | null>(null)
  const [testing, setTesting] = useState(false)
  const focus = useRef<Focus>(null)

  // Fill the form once the saved template arrives.
  if (existing.data && loadedId !== existing.data.id) {
    setLoadedId(existing.data.id)
    setName(existing.data.name)
    setSubject(existing.data.subject)
    setCategory(existing.data.category ?? "")
    setRows((existing.data.blocks ?? []).map(keyed))
  }

  const blocks = strip(rows)
  const draft = useDebounce(JSON.stringify({ subject, blocks }), 500)
  const [preview, setPreview] = useState<RenderedEmail | null>(null)
  const [previewError, setPreviewError] = useState(false)
  useEffect(() => {
    const d = JSON.parse(draft) as { subject: string; blocks: EmailBlock[] }
    if (!d.blocks.length) return
    let live = true
    emailTemplatesApi
      .preview(d)
      .then((r) => {
        if (!live) return
        setPreview(r)
        setPreviewError(false)
      })
      .catch(() => live && setPreviewError(true))
    return () => {
      live = false
    }
  }, [draft])

  const save = useMutate(
    (body: EmailTemplateBody) => (id ? emailTemplatesApi.update(id, body) : emailTemplatesApi.create(body)),
    {
      success: "Email template saved",
      invalidate: [["email-templates"]],
      onSuccess: (r) => {
        if (!id) router.replace(`/campaigns/templates/email/edit?id=${r.id}`)
      },
    },
  )

  const update = (i: number, patch: Partial<Row>) => setRows((old) => old.map((r, j) => (j === i ? ({ ...r, ...patch } as Row) : r)))
  const move = (i: number, by: number) =>
    setRows((old) => {
      const j = i + by
      if (j < 0 || j >= old.length) return old
      const next = [...old]
      ;[next[i], next[j]] = [next[j], next[i]]
      return next
    })
  const insertTag = (tag: string) => {
    const f = focus.current
    if (f === "subject" || f === null) {
      setSubject((s) => `${s}${s && !s.endsWith(" ") ? " " : ""}${tag}`)
      return
    }
    setRows((old) =>
      old.map((r, j) => {
        if (j !== f.index) return r
        const current = String((r as unknown as Record<string, string | undefined>)[f.field] ?? "")
        return { ...r, [f.field]: current + tag } as Row
      }),
    )
  }

  const ready = name.trim() && subject.trim() && rows.length > 0

  if (id && existing.isLoading) return <Skeleton className="h-96" />
  if (id && existing.error) return <ErrorState error={existing.error} onRetry={() => existing.refetch()} />

  return (
    <>
      <PageHeader
        back="/campaigns/templates/email"
        title={id ? t("Edit email template") : t("New email template")}
        actions={
          <>
            {id && (
              <Button variant="outline" onClick={() => setTesting(true)}>
                <SendHorizontal /> Test send
              </Button>
            )}
            <Button
              loading={save.isPending}
              disabled={!ready}
              onClick={() => save.mutate({ name: name.trim(), subject: subject.trim(), category: category || null, blocks })}
            >
              Save
            </Button>
          </>
        }
      />
      <div className="grid gap-4 lg:grid-cols-[minmax(0,1fr)_minmax(0,1fr)]">
        <div className="space-y-4">
          <Card className="space-y-3 p-4">
            <div className="grid gap-3 sm:grid-cols-[1fr_160px]">
              <Field label="Template name" htmlFor="et-name" required>
                <Input id="et-name" maxLength={100} value={name} onChange={(e) => setName(e.target.value)} placeholder="order_follow_up" />
              </Field>
              <Field label="Category" htmlFor="et-cat">
                <Select id="et-cat" value={category} onChange={(e) => setCategory(e.target.value as typeof category)}>
                  <option value="">None</option>
                  <option value="utility">Utility</option>
                  <option value="marketing">Marketing</option>
                </Select>
              </Field>
            </div>
            <Field label="Subject" htmlFor="et-subject" required>
              <Input id="et-subject" maxLength={255} value={subject} onFocus={() => (focus.current = "subject")} onChange={(e) => setSubject(e.target.value)} placeholder="Your order, {{first_name}}" />
            </Field>
            {tags.data && (
              <div className="flex flex-wrap items-center gap-1.5">
                <span className="text-xs text-muted">
                  <T>Merge tags (added where you last typed):</T>
                </span>
                {tags.data.map((tg) => (
                  <button
                    key={tg.key}
                    type="button"
                    title={t(tg.label)}
                    onMouseDown={(e) => e.preventDefault()}
                    onClick={() => insertTag(tg.tag)}
                    className="rounded-md border border-border bg-surface-2 px-1.5 py-0.5 font-mono text-[11px] hover:border-primary hover:text-primary"
                  >
                    {tg.tag}
                  </button>
                ))}
              </div>
            )}
          </Card>
          <Card className="p-4">
            <h2 className="mb-2 text-sm font-semibold">
              <T>Add a block</T>
            </h2>
            <div className="grid grid-cols-3 gap-2 sm:grid-cols-6">
              {PALETTE.map((p) => (
                <button
                  key={p.type}
                  type="button"
                  disabled={rows.length >= 40}
                  onClick={() => setRows((old) => [...old, keyed(blank(p.type))])}
                  className="flex flex-col items-center gap-1 rounded-xl border border-border px-2 py-3 text-xs font-medium hover:border-primary hover:text-primary disabled:opacity-50 [&_svg]:size-4"
                >
                  {p.icon}
                  {t(p.label)}
                </button>
              ))}
            </div>
          </Card>
          <ol className="space-y-3">
            {rows.map((b, i) => (
              <li key={b.key}>
                <Card className="space-y-2 p-3">
                  <div className="flex items-center gap-1">
                    <span className="flex-1 text-xs font-medium text-muted">{t(LABELS[b.type])}</span>
                    <Button variant="ghost" size="icon-sm" aria-label="Move up" disabled={i === 0} onClick={() => move(i, -1)}>
                      <ArrowUp />
                    </Button>
                    <Button variant="ghost" size="icon-sm" aria-label="Move down" disabled={i === rows.length - 1} onClick={() => move(i, 1)}>
                      <ArrowDown />
                    </Button>
                    <Button variant="ghost" size="icon-sm" aria-label="Remove block" onClick={() => setRows((old) => old.filter((_, j) => j !== i))}>
                      <Trash2 />
                    </Button>
                  </div>
                  <BlockFields b={b} set={(patch) => update(i, patch)} onFocus={(field) => (focus.current = { index: i, field })} />
                </Card>
              </li>
            ))}
          </ol>
        </div>
        <div className="lg:sticky lg:top-4 lg:self-start">
          <Card className="overflow-hidden">
            <div className="border-b border-border px-4 py-2.5 text-sm">
              <span className="text-muted">
                <T>Subject</T>:{" "}
              </span>
              <span className="font-medium">{preview?.subject || subject}</span>
            </div>
            {previewError && (
              <p className="px-4 pt-3 text-xs text-muted">
                <T>Fill in every block to update the preview.</T>
              </p>
            )}
            {preview ? (
              <iframe title={t("Email preview")} sandbox="" srcDoc={preview.html} className="h-[70vh] w-full bg-surface" />
            ) : (
              <Skeleton className="m-4 h-96" />
            )}
          </Card>
        </div>
      </div>
      {testing && id && <TestSendDialog id={id} onClose={() => setTesting(false)} />}
    </>
  )
}
