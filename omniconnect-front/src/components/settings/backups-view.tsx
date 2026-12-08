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
import { backupsApi } from "@/api/settings.api"
import { contactsApi } from "@/api/contacts.api"
import { useDebounce } from "@/hooks/use-debounce"
import { errorMessage } from "@/lib/http"
import { cn, downloadBlob, formatNumber, humanize } from "@/lib/utils"
import { Input } from "@/components/ui/input"

const MODULES = [
  { key: "contacts", label: "Contacts & attributes" },
  { key: "tags", label: "Tags" },
  { key: "segments", label: "Segments" },
  { key: "templates", label: "Message templates" },
  { key: "canned_responses", label: "Canned responses" },
  { key: "chatbots", label: "Chatbots" },
  { key: "rules", label: "Rules" },
  { key: "drips", label: "Drips & sequences" },
  { key: "products", label: "Products" },
  { key: "materials", label: "Materials" },
]

function DropZone({ file, onFile, accept, hint }: { file: File | null; onFile: (f: File | null) => void; accept: string; hint: string }) {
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
      <span className="text-sm font-medium">{file ? file.name : "Drop a file here, or click to choose"}</span>
      <span className="text-xs text-muted">{hint}</span>
      <input ref={ref} type="file" accept={accept} hidden onChange={(e) => onFile(e.target.files?.[0] ?? null)} />
    </button>
  )
}

function ExportCard() {
  const [selected, setSelected] = useState<string[]>(MODULES.map((m) => m.key))
  const [busy, setBusy] = useState(false)
  const run = async () => {
    setBusy(true)
    try {
      const blob = await backupsApi.export({ modules: selected })
      downloadBlob(blob, `omniconnect-backup-${new Date().toISOString().slice(0, 10)}.json`)
      toast.success("Backup downloaded")
    } catch (e) {
      toast.error(errorMessage(e))
    } finally {
      setBusy(false)
    }
  }
  return (
    <Card>
      <CardHeader title="Export a backup" description="Download the parts of your workspace you choose as one file." />
      <CardBody className="space-y-4">
        <div className="flex flex-wrap gap-2">
          {MODULES.map((m) => {
            const on = selected.includes(m.key)
            return (
              <button
                key={m.key}
                aria-pressed={on}
                onClick={() => setSelected(on ? selected.filter((x) => x !== m.key) : [...selected, m.key])}
                className={cn(
                  "rounded-lg border px-3 py-1.5 text-[13px] transition-colors",
                  on ? "border-primary bg-primary-soft text-primary-strong" : "border-border text-muted hover:text-fg",
                )}
              >
                {m.label}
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
  const [file, setFile] = useState<File | null>(null)
  const [mode, setMode] = useState<"merge" | "replace">("merge")
  const [busy, setBusy] = useState(false)
  const [result, setResult] = useState<Record<string, number> | null>(null)
  const run = async () => {
    if (!file) return
    if (mode === "replace" && !(await confirm({ title: "Replace existing data?", description: "Records in the backup overwrite matching records in this workspace.", danger: true, confirmLabel: "Replace" })))
      return
    setBusy(true)
    try {
      const res = await backupsApi.import(file, mode)
      setResult(res?.imported ?? {})
      setFile(null)
      toast.success("Backup imported")
    } catch (e) {
      toast.error(errorMessage(e))
    } finally {
      setBusy(false)
    }
  }
  return (
    <Card>
      <CardHeader title="Restore from a backup" description="Import a file exported from OmniConnect." />
      <CardBody className="space-y-4">
        <DropZone file={file} onFile={setFile} accept=".json,.zip" hint="OmniConnect backup (.json or .zip)" />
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
            <FileUp /> Import
          </Button>
        </div>
        {result && (
          <ul className="grid grid-cols-2 gap-2 rounded-xl bg-success-soft p-3 text-sm sm:grid-cols-3">
            {Object.entries(result).map(([k, v]) => (
              <li key={k}>
                <span className="font-semibold tabular-nums">{formatNumber(v)}</span> {humanize(k).toLowerCase()}
              </li>
            ))}
          </ul>
        )}
      </CardBody>
    </Card>
  )
}

function ChatImportCard() {
  const [file, setFile] = useState<File | null>(null)
  const [search, setSearch] = useState("")
  const [contactId, setContactId] = useState("")
  const [busy, setBusy] = useState(false)
  const q = useDebounce(search, 300)
  const contacts = useQuery({ queryKey: ["contacts", "pick", q], queryFn: () => contactsApi.list({ search: q, per_page: 20 }) })
  const run = async () => {
    if (!file) return
    setBusy(true)
    try {
      const res = await backupsApi.importChat(file, contactId || undefined)
      toast.success(`Imported ${formatNumber(res?.messages ?? 0)} messages`)
      setFile(null)
    } catch (e) {
      toast.error(errorMessage(e))
    } finally {
      setBusy(false)
    }
  }
  return (
    <Card>
      <CardHeader title="Import a WhatsApp chat" description="Bring history from the WhatsApp app: in a chat, tap More, then Export chat, and upload the .txt or .zip here." />
      <CardBody className="space-y-4">
        <DropZone file={file} onFile={setFile} accept=".txt,.zip" hint="Exported chat (.txt or .zip)" />
        <div className="grid gap-3 sm:grid-cols-2">
          <Field label="Find contact">
            <Input value={search} onChange={(e) => setSearch(e.target.value)} placeholder="Name or number" />
          </Field>
          <Field label="Attach to contact" hint="Leave empty to match by the number in the file.">
            <Select value={contactId} onChange={(e) => setContactId(e.target.value)}>
              <option value="">Match automatically</option>
              {(contacts.data?.items ?? []).map((c) => (
                <option key={c.id} value={c.id}>
                  {c.name} {c.phone ?? c.contact_no ?? ""}
                </option>
              ))}
            </Select>
          </Field>
        </div>
        <div className="flex justify-end">
          <Button disabled={!file} loading={busy} onClick={run}>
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
      <PageHeader title="Backups" description="Keep a copy of your workspace, move data between workspaces, or bring in old chats." />
      <div className="space-y-5">
        <ExportCard />
        <ImportCard />
        <ChatImportCard />
      </div>
    </>
  )
}
