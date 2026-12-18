"use client"

import { useRef, useState } from "react"
import { useQuery } from "@tanstack/react-query"
import { Download, FileUp, MessageSquareText, UploadCloud } from "lucide-react"
import { toast } from "sonner"
import { Button } from "@/components/ui/button"
import { Card, CardBody, CardHeader } from "@/components/ui/card"
import { Field, Select } from "@/components/ui/input"
import { Tabs } from "@/components/ui/tabs"
import { PageHeader } from "@/components/shared/page-header"
import { confirm } from "@/components/shared/confirm"
import { backupsApi, type BackupModule } from "@/api/settings.api"
import { contactsApi } from "@/api/contacts.api"
import { useDebounce } from "@/hooks/use-debounce"
import { useAuthStore } from "@/store/auth-store"
import { errorMessage } from "@/lib/http"
import { useT } from "@/lib/i18n"
import { cn, downloadBlob, formatNumber, humanize } from "@/lib/utils"
import { Input } from "@/components/ui/input"

const MODULES: { key: BackupModule; label: string; hint: string }[] = [
  { key: "conversations", label: "Conversations", hint: "Chats with messages, notes and tags" },
  { key: "contacts", label: "Contacts", hint: "Contacts with attributes and tags" },
  { key: "tags", label: "Tags", hint: "Your tag list" },
  { key: "canned_responses", label: "Canned responses", hint: "Saved quick replies" },
  { key: "text_materials", label: "Text materials", hint: "Reusable text snippets" },
]

function DropZone({ file, onFile, accept, hint }: { file: File | null; onFile: (f: File | null) => void; accept: string; hint: string }) {
  const t = useT()
  const ref = useRef<HTMLInputElement>(null)
  const [over, setOver] = useState(false)
  return (
    <button
      type="button"
      onClick={() => ref.current?.click()}
      onDragOver={(e) => {
        e.preventDefault()
        setOver(true)
      }}
      onDragLeave={() => setOver(false)}
      onDrop={(e) => {
        e.preventDefault()
        setOver(false)
        onFile(e.dataTransfer.files?.[0] ?? null)
      }}
      className={cn(
        "flex w-full flex-col items-center gap-2 rounded-xl border-2 border-dashed px-4 py-8 text-center transition-colors",
        over ? "border-primary bg-primary-soft/40" : "border-border hover:border-primary/50",
      )}
    >
      <UploadCloud className="size-7 text-primary" />
      <span className="text-sm font-medium">{file ? file.name : t("Drop a file here, or click to choose")}</span>
      <span className="text-xs text-muted">{t(hint)}</span>
      <input ref={ref} type="file" accept={accept} hidden onChange={(e) => onFile(e.target.files?.[0] ?? null)} />
    </button>
  )
}

function ExportCard() {
  const t = useT()
  const [selected, setSelected] = useState<BackupModule[]>(MODULES.map((m) => m.key))
  const [busy, setBusy] = useState(false)
  const run = async () => {
    setBusy(true)
    try {
      const blob = await backupsApi.export({ modules: selected })
      downloadBlob(blob, `omniconnect-backup-${new Date().toISOString().slice(0, 10)}.zip`)
      toast.success(t("Backup downloaded"))
    } catch (e) {
      toast.error(errorMessage(e))
    } finally {
      setBusy(false)
    }
  }
  return (
    <Card>
      <CardHeader title="Export a backup" description="Download the parts of your workspace you choose as one encrypted .zip file. It can only be restored into this workspace." />
      <CardBody className="space-y-4">
        <div className="flex flex-wrap gap-2">
          {MODULES.map((m) => {
            const on = selected.includes(m.key)
            return (
              <button
                key={m.key}
                type="button"
                title={t(m.hint)}
                aria-pressed={on}
                onClick={() => setSelected(on ? selected.filter((x) => x !== m.key) : [...selected, m.key])}
                className={cn(
                  "rounded-lg border px-3 py-1.5 text-[13px] transition-colors",
                  on ? "border-primary bg-primary-soft text-primary-strong" : "border-border text-muted hover:text-fg",
                )}
              >
                {t(m.label)}
              </button>
            )
          })}
        </div>
        <div className="flex justify-end">
          <Button disabled={!selected.length} loading={busy} onClick={run}>
            <Download /> Download backup
          </Button>
        </div>
      </CardBody>
    </Card>
  )
}

function ImportCard() {
  const t = useT()
  const [file, setFile] = useState<File | null>(null)
  const [mode, setMode] = useState<"merge" | "replace">("merge")
  const [busy, setBusy] = useState(false)
  const [result, setResult] = useState<{ imported: Record<string, number>; skipped: Record<string, number> } | null>(null)
  const pick = (f: File | null) => {
    if (f && !f.name.toLowerCase().endsWith(".zip")) {
      toast.error(t("Choose an OmniConnect backup (.zip)"))
      return
    }
    setFile(f)
  }
  const run = async () => {
    if (!file) return
    if (
      mode === "replace" &&
      !(await confirm({
        title: "Replace existing data?",
        description: "Conversations in this workspace are replaced by the ones in the backup, and matching records are overwritten.",
        danger: true,
        confirmLabel: "Replace",
      }))
    )
      return
    setBusy(true)
    try {
      const res = await backupsApi.import(file, mode)
      setResult({ imported: res?.imported ?? {}, skipped: res?.skipped ?? {} })
      setFile(null)
      toast.success(t("Backup restored"))
    } catch (e) {
      toast.error(errorMessage(e))
    } finally {
      setBusy(false)
    }
  }
  const skipped = Object.entries(result?.skipped ?? {}).filter(([, v]) => typeof v === "number" && v > 0)
  return (
    <Card>
      <CardHeader title="Restore from a backup" description="Import a .zip backup exported from this workspace." />
      <CardBody className="space-y-4">
        <DropZone file={file} onFile={pick} accept=".zip,application/zip" hint="OmniConnect backup (.zip)" />
        <div className="flex flex-wrap items-center justify-between gap-3">
          <Tabs<"merge" | "replace">
            size="sm"
            value={mode}
            onChange={setMode}
            items={[
              { value: "merge", label: "Add to existing" },
              { value: "replace", label: "Replace matches" },
            ]}
          />
          <Button disabled={!file} loading={busy} onClick={run}>
            <FileUp /> Restore
          </Button>
        </div>
        {result && (
          <div className="space-y-2 rounded-xl bg-success-soft p-3 text-sm">
            <ul className="grid grid-cols-2 gap-2 sm:grid-cols-3">
              {Object.entries(result.imported).map(([k, v]) => (
                <li key={k}>
                  <span className="font-semibold tabular-nums">{formatNumber(Number(v) || 0)}</span> {t(humanize(k)).toLowerCase()}
                </li>
              ))}
            </ul>
            {skipped.length > 0 && (
              <p className="text-xs text-muted">
                {t("Already here, skipped: {list}", { list: skipped.map(([k, v]) => `${formatNumber(v)} ${t(humanize(k)).toLowerCase()}`).join(", ") })}
              </p>
            )}
          </div>
        )}
      </CardBody>
    </Card>
  )
}

const isoDay = (d: Date) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, "0")}-${String(d.getDate()).padStart(2, "0")}`

function ChatImportCard() {
  const t = useT()
  const businessName = useAuthStore((s) => s.business?.name ?? "")
  const [file, setFile] = useState<File | null>(null)
  const [search, setSearch] = useState("")
  const [contactId, setContactId] = useState("")
  const [self, setSelf] = useState("")
  const today = new Date()
  const earliest = new Date(today.getFullYear(), today.getMonth() - 2, today.getDate())
  const [from, setFrom] = useState(isoDay(earliest))
  const [to, setTo] = useState(isoDay(today))
  const [order, setOrder] = useState<"auto" | "dmy" | "mdy">("auto")
  const [busy, setBusy] = useState(false)
  const q = useDebounce(search, 300)
  const contacts = useQuery({ queryKey: ["contacts", "pick", q], queryFn: () => contactsApi.list({ search: q, per_page: 20 }) })
  const items = contacts.data?.items ?? []
  const contact = items.find((c) => c.id === contactId)
  const selfName = self || businessName

  const run = async () => {
    if (!file || !contact) return
    const number = String(contact.phone ?? contact.contact_no ?? "").replace(/\D/g, "")
    const cc = String(contact.country_code ?? "").replace(/\D/g, "")
    if (!number || !cc) return toast.error(t("This contact has no full phone number. Add the country code and number first."))
    setBusy(true)
    try {
      const res = await backupsApi.importChat({
        file,
        country_code: cc,
        contact_no: number,
        contact_name: contact.name || undefined,
        self_participant: selfName.trim(),
        date_from: from,
        date_to: to,
        date_order: order,
      })
      const dup = res?.skipped?.duplicates ?? 0
      toast.success(
        dup
          ? t("Imported {n} messages, skipped {dup} already imported", { n: formatNumber(res?.imported?.messages ?? 0), dup: formatNumber(dup) })
          : t("Imported {n} messages", { n: formatNumber(res?.imported?.messages ?? 0) }),
      )
      setFile(null)
    } catch (e) {
      toast.error(errorMessage(e))
    } finally {
      setBusy(false)
    }
  }
  return (
    <Card>
      <CardHeader
        title="Import a WhatsApp chat"
        description="Bring history from the WhatsApp app: in a chat, tap More, then Export chat, and upload the .txt or .zip here. Messages from the last 2 months can be imported."
      />
      <CardBody className="space-y-4">
        <DropZone file={file} onFile={setFile} accept=".txt,.zip" hint="Exported chat (.txt or .zip)" />
        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
          <Field label="Find contact">
            <Input value={search} onChange={(e) => setSearch(e.target.value)} placeholder="Name or number" />
          </Field>
          <Field label="Contact" required hint="The chat is added to this contact's conversation.">
            <Select value={contactId} onChange={(e) => setContactId(e.target.value)}>
              <option value="">Choose a contact</option>
              {items.map((c) => (
                <option key={c.id} value={c.id}>
                  {c.name} {c.country_code ? `+${String(c.country_code).replace(/\D/g, "")} ` : ""}
                  {c.phone ?? c.contact_no ?? ""}
                </option>
              ))}
            </Select>
          </Field>
          <Field label="Your name in the chat" required hint="Lines from this name are imported as messages you sent.">
            <Input value={selfName} onChange={(e) => setSelf(e.target.value)} placeholder="e.g. My Shop" />
          </Field>
          <Field label="Date format in the file">
            <Select value={order} onChange={(e) => setOrder(e.target.value as "auto" | "dmy" | "mdy")}>
              <option value="auto">Detect automatically</option>
              <option value="dmy">Day / month / year</option>
              <option value="mdy">Month / day / year</option>
            </Select>
          </Field>
          <Field label="From" required>
            <Input type="date" value={from} min={isoDay(earliest)} max={to} onChange={(e) => setFrom(e.target.value)} />
          </Field>
          <Field label="To" required>
            <Input type="date" value={to} min={from} max={isoDay(today)} onChange={(e) => setTo(e.target.value)} />
          </Field>
        </div>
        <div className="flex justify-end">
          <Button disabled={!file || !contact || !selfName.trim() || !from || !to} loading={busy} onClick={run}>
            <MessageSquareText /> Import chat
          </Button>
        </div>
      </CardBody>
    </Card>
  )
}

export function BackupsView() {
  return (
    <>
      <PageHeader title="Backups" description="Keep a copy of your workspace, restore it, or bring in old chats." />
      <div className="space-y-5">
        <ExportCard />
        <ImportCard />
        <ChatImportCard />
      </div>
    </>
  )
}
