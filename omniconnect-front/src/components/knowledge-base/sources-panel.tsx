"use client"

import { useState } from "react"
import { FileText, Globe, Plus, RefreshCw, Search, Sheet as SheetIcon, Trash2 } from "lucide-react"
import { knowledgeSourcesApi } from "@/api/ai-chatbots.api"
import { Badge } from "@/components/ui/badge"
import { Button } from "@/components/ui/button"
import { Dialog } from "@/components/ui/dialog"
import { Field, Input, Select } from "@/components/ui/input"
import { Switch } from "@/components/ui/switch"
import { Tabs } from "@/components/ui/tabs"
import { confirm } from "@/components/shared/confirm"
import { DataTable } from "@/components/shared/data-table"
import { useList } from "@/hooks/use-list"
import { useMutate } from "@/hooks/use-mutate"
import { cn, formatDate, formatNumber } from "@/lib/utils"
import { useT } from "@/lib/i18n"
import type { KnowledgeChunk, KnowledgeMatch, KnowledgeSource } from "@/types/ai"

const TYPES = {
  file: { label: "File", icon: FileText },
  url: { label: "Web page", icon: Globe },
  google_sheet: { label: "Google Sheet", icon: SheetIcon },
}

function AddSource({ kbId, onClose }: { kbId: string; onClose: () => void }) {
  const t = useT()
  const [type, setType] = useState<KnowledgeSource["type"]>("file")
  const [name, setName] = useState("")
  const [file, setFile] = useState<File | null>(null)
  const [url, setUrl] = useState("")
  const [sheet, setSheet] = useState("")
  const [over, setOver] = useState(false)
  const add = useMutate(
    () => {
      const label = name.trim() || undefined
      return type === "file" ? knowledgeSourcesApi.addFile(kbId, file!, label) : knowledgeSourcesApi.addLink(kbId, { type, url: url.trim(), name: label, sheet_name: type === "google_sheet" ? sheet.trim() || undefined : undefined })
    },
    { success: (s) => (s.status === "failed" ? "Added, but it could not be read" : "Source added"), invalidate: [["knowledge-bases"]], onSuccess: onClose },
  )
  const ready = type === "file" ? !!file : !!url.trim()
  return (
    <Dialog
      open
      onClose={onClose}
      title="Add a source"
      description="Its text is read once. Read it again whenever the original changes."
      footer={
        <>
          <Button variant="ghost" onClick={onClose}>
            Cancel
          </Button>
          <Button disabled={!ready} loading={add.isPending} onClick={() => add.mutate(undefined)}>
            Add source
          </Button>
        </>
      }
    >
      <div className="space-y-4">
        <Tabs<KnowledgeSource["type"]>
          value={type}
          onChange={setType}
          size="sm"
          items={[
            { value: "file", label: "File" },
            { value: "url", label: "Web page" },
            { value: "google_sheet", label: "Google Sheet" },
          ]}
        />
        {type === "file" && (
          <label
            onDragOver={(e) => {
              e.preventDefault()
              setOver(true)
            }}
            onDragLeave={() => setOver(false)}
            onDrop={(e) => {
              e.preventDefault()
              setOver(false)
              if (e.dataTransfer.files[0]) setFile(e.dataTransfer.files[0])
            }}
            className={cn("flex cursor-pointer flex-col items-center gap-1 rounded-xl border border-dashed p-6 text-center text-sm focus-within:border-primary", over ? "border-primary bg-primary-soft" : "border-border hover:bg-surface-2/60")}
          >
            <FileText className="size-6 text-muted" />
            <span className="max-w-full truncate font-medium">{file ? file.name : t("Choose a file or drop it here")}</span>
            <span className="text-[13px] text-muted">{t("Word, text, Markdown, CSV, JSON or PDF, up to 10 MB")}</span>
            <input type="file" aria-label={t("File")} className="sr-only" accept=".txt,.md,.csv,.json,.docx,.pdf" onChange={(e) => setFile(e.target.files?.[0] ?? null)} />
          </label>
        )}
        {type === "url" && (
          <Field label="Page address" required htmlFor="src-url" hint="One page. Add each page you need.">
            <Input id="src-url" type="url" value={url} onChange={(e) => setUrl(e.target.value)} placeholder="https://example.com/delivery" />
          </Field>
        )}
        {type === "google_sheet" && (
          <>
            <Field label="Spreadsheet link" required htmlFor="src-sheet" hint="The first row must hold the column names. Connect Google under Connectors, Integrations first.">
              <Input id="src-sheet" value={url} onChange={(e) => setUrl(e.target.value)} placeholder="https://docs.google.com/spreadsheets/d/…" />
            </Field>
            <Field label="Sheet name" htmlFor="src-tab" hint="Empty: the first sheet.">
              <Input id="src-tab" value={sheet} onChange={(e) => setSheet(e.target.value)} />
            </Field>
          </>
        )}
        <Field label="Name" htmlFor="src-name" hint="Empty: the file name or page title.">
          <Input id="src-name" value={name} maxLength={255} onChange={(e) => setName(e.target.value)} />
        </Field>
      </div>
    </Dialog>
  )
}

function SourceText({ source, onClose }: { source: KnowledgeSource; onClose: () => void }) {
  const list = useList<KnowledgeChunk>(["knowledge-bases", "sources", source.id, "chunks"], (p) => knowledgeSourcesApi.chunks(source.id, p))
  return (
    <Dialog open onClose={onClose} size="lg" title={source.name} description={source.type === "file" ? "The text the AI agents read." : source.location}>
      {source.status === "failed" && <p className="mb-3 rounded-lg bg-danger-soft px-3 py-2 text-sm text-danger">{source.error}</p>}
      <DataTable<KnowledgeChunk>
        rows={list.items}
        rowKey={(r) => r.id}
        loading={list.isLoading}
        fetching={list.isFetching}
        error={list.error}
        pagination={list.pagination}
        onPageChange={list.setPage}
        empty={{ title: "No text yet" }}
        columns={[{ key: "c", header: "Text", cell: (c) => <p className="whitespace-pre-wrap text-[13px]">{c.content}</p> }]}
      />
    </Dialog>
  )
}

/** Files, pages and sheets of one knowledge base. */
export function SourcesPanel({ kbId }: { kbId: string }) {
  const t = useT()
  const [adding, setAdding] = useState(false)
  const [open, setOpen] = useState<KnowledgeSource | null>(null)
  const list = useList<KnowledgeSource>(["knowledge-bases", kbId, "sources"], (p) => knowledgeSourcesApi.list(kbId, p), { pollWhile: (rows) => rows.some((s) => s.status === "pending") })
  const inv = [["knowledge-bases"]]
  const toggle = useMutate((s: KnowledgeSource) => knowledgeSourcesApi.update(s.id, { is_active: !s.is_active }), { success: (s) => (s.is_active ? "The AI agents will use this source" : "The AI agents will skip this source"), invalidate: inv })
  const reindex = useMutate((id: string) => knowledgeSourcesApi.reindex(id), { success: (s) => (s.status === "failed" ? "It could not be read" : "Read again"), invalidate: inv })
  const remove = useMutate((id: string) => knowledgeSourcesApi.remove(id), { success: "Source deleted", invalidate: inv })
  const add = (
    <Button size="sm" onClick={() => setAdding(true)}>
      <Plus /> Add source
    </Button>
  )
  return (
    <>
      <DataTable<KnowledgeSource>
        rows={list.items}
        rowKey={(r) => r.id}
        loading={list.isLoading}
        fetching={list.isFetching}
        error={list.error}
        onRetry={() => list.refetch()}
        pagination={list.pagination}
        onPageChange={list.setPage}
        search={list.search}
        onSearch={list.setSearch}
        searchPlaceholder="Search sources"
        onRowClick={setOpen}
        toolbar={add}
        empty={{ title: list.search ? "No source matches" : "No files or pages yet", description: "Add a price list, a policy or a page of your website. The AI agents answer from its text.", action: add }}
        columns={[
          {
            key: "on",
            header: "AI",
            className: "w-16",
            cell: (s) => (
              <span onClick={(e) => e.stopPropagation()}>
                <Switch label={t("Use {name}", { name: s.name })} checked={s.is_active} onCheckedChange={() => toggle.mutate(s)} />
              </span>
            ),
          },
          {
            key: "name",
            header: "Source",
            cell: (s) => {
              const Icon = TYPES[s.type].icon
              return (
                <div className="flex min-w-0 items-center gap-2.5">
                  <Icon className="size-4 shrink-0 text-muted" />
                  <div className="min-w-0">
                    <p className="max-w-64 truncate font-medium sm:max-w-sm">{s.name}</p>
                    <p className="text-[13px] text-muted">
                      {t(TYPES[s.type].label)}, {s.chunks_count === 1 ? t("1 part") : t("{count} parts", { count: formatNumber(s.chunks_count) })}
                    </p>
                  </div>
                </div>
              )
            },
          },
          {
            key: "status",
            header: "Status",
            cell: (s) =>
              s.status === "failed" ? (
                <div>
                  <Badge tone="danger">{t("Not read")}</Badge>
                  <p className="mt-1 line-clamp-2 max-w-60 text-xs text-muted">{s.error}</p>
                </div>
              ) : (
                <Badge tone={s.status === "indexed" ? "success" : "warning"}>{s.status === "indexed" ? t("Ready") : t("Reading…")}</Badge>
              ),
          },
          { key: "at", header: "Last read", hideOnMobile: true, cell: (s) => <span className="text-muted">{s.indexed_at ? formatDate(s.indexed_at, true) : "—"}</span> },
          {
            key: "actions",
            header: <span className="sr-only">{t("Actions")}</span>,
            className: "w-24 text-right",
            cell: (s) => (
              <div className="flex justify-end" onClick={(e) => e.stopPropagation()}>
                <Button variant="ghost" size="icon-sm" aria-label={t("Read {name} again", { name: s.name })} disabled={reindex.isPending} onClick={() => reindex.mutate(s.id)}>
                  <RefreshCw />
                </Button>
                <Button
                  variant="ghost"
                  size="icon-sm"
                  aria-label={t("Delete {name}", { name: s.name })}
                  onClick={async () => {
                    if (await confirm({ title: t("Delete “{name}”?", { name: s.name }), description: "The AI agents stop using its text.", danger: true, confirmLabel: "Delete" })) remove.mutate(s.id)
                  }}
                >
                  <Trash2 />
                </Button>
              </div>
            ),
          },
        ]}
      />
      {adding && <AddSource kbId={kbId} onClose={() => setAdding(false)} />}
      {open && <SourceText source={open} onClose={() => setOpen(null)} />}
    </>
  )
}

/** Shows which knowledge a question finds, best match first. */
export function KnowledgeTest({ kbId }: { kbId: string }) {
  const t = useT()
  const [q, setQ] = useState("")
  const [limit, setLimit] = useState(3)
  const [found, setFound] = useState<KnowledgeMatch[] | null>(null)
  const run = useMutate(() => knowledgeSourcesApi.query(kbId, { query: q.trim(), limit }), { onSuccess: setFound })
  return (
    <div className="space-y-4">
      <form
        className="flex flex-wrap gap-2"
        onSubmit={(e) => {
          e.preventDefault()
          if (q.trim()) run.mutate(undefined)
        }}
      >
        <div className="min-w-52 flex-1">
          <Input icon={<Search />} value={q} maxLength={500} onChange={(e) => setQ(e.target.value)} placeholder="How long does a refund take?" aria-label="Question to look up" />
        </div>
        <Select aria-label={t("Number of matches")} value={limit} onChange={(e) => setLimit(Number(e.target.value))} className="w-32">
          {[3, 5, 10].map((n) => (
            <option key={n} value={n}>
              {t("Top {n}", { n })}
            </option>
          ))}
        </Select>
        <Button type="submit" loading={run.isPending} disabled={!q.trim()}>
          Search
        </Button>
      </form>
      <p className="text-[13px] text-muted">{t("The search matches words, not meaning. If an answer is missing here, add the words your customers use.")}</p>
      {found?.length === 0 && <p className="rounded-xl bg-surface-2/60 px-4 py-6 text-center text-sm text-muted">{t("Nothing here matches that question.")}</p>}
      <ul className="space-y-2">
        {found?.map((m, i) => (
          <li key={m.id} className="rounded-xl border border-border bg-surface p-4">
            <p className="flex items-center gap-2 text-sm font-medium">
              <span className="grid size-5 shrink-0 place-items-center rounded-full bg-primary-soft text-[11px] text-primary-strong">{i + 1}</span>
              <span className="min-w-0 truncate">{m.title || t("Untitled")}</span>
              <Badge className="ml-auto">{m.kind === "entry" ? t("Question and answer") : t("Source")}</Badge>
            </p>
            <p className="mt-1.5 line-clamp-6 whitespace-pre-wrap text-[13px] text-muted">{m.content}</p>
          </li>
        ))}
      </ul>
    </div>
  )
}
