"use client"

import { useMemo, useState } from "react"
import Link from "next/link"
import { useQuery } from "@tanstack/react-query"
import { AnimatePresence, motion } from "framer-motion"
import { AlertTriangle, CheckCircle2, FileSpreadsheet, UploadCloud } from "lucide-react"
import { toast } from "sonner"
import { contactsApi, tagsApi, type ContactBody } from "@/api/contacts.api"
import { Button, buttonClass } from "@/components/ui/button"
import { Card, CardBody } from "@/components/ui/card"
import { Field, Input, Select } from "@/components/ui/input"
import { Switch } from "@/components/ui/switch"
import { ChipInput } from "@/components/shared/chip-input"
import { PageHeader } from "@/components/shared/page-header"
import { AnimatedCounter } from "@/components/shared/animated-counter"
import { ContactsNav } from "@/components/contacts/contacts-nav"
import { parseXlsx } from "@/components/contacts/xlsx"
import { parseCsv } from "@/lib/csv"
import { errorMessage } from "@/lib/http"
import { T, useT } from "@/lib/i18n"
import { cn } from "@/lib/utils"

/** Matches `ContactService::IMPORT_MAX_ROWS` on the API. */
const MAX_ROWS = 10_000

interface ImportCheck {
  valid: number
  invalid: number
  /** Rows repeating an earlier row's number in the same file. */
  duplicates: number
  /** Valid rows whose number is already a contact. */
  existing: number
  /** Valid rows that will create a new contact. */
  new: number
  errors?: { row: number; message: string }[]
}

type Target = "name" | "phone" | "email" | "tags" | "source" | "ignore" | `attr:${string}`
const STEPS = ["Upload", "Match columns", "Review", "Done"]

function guess(header: string): Target {
  const h = header.toLowerCase()
  if (/phone|mobile|whatsapp|number|contact/.test(h)) return "phone"
  if (/mail/.test(h)) return "email"
  if (/name/.test(h)) return "name"
  if (/tag|label/.test(h)) return "tags"
  if (/source/.test(h)) return "source"
  return `attr:${header}`
}

export function ImportView() {
  const [step, setStep] = useState(0)
  const [file, setFile] = useState<string>("")
  const [rows, setRows] = useState<string[][]>([])
  const [map, setMap] = useState<Target[]>([])
  const [cc, setCc] = useState("91")
  const [tags, setTags] = useState<string[]>([])
  const [update, setUpdate] = useState(true)
  const [drag, setDrag] = useState(false)
  const [busy, setBusy] = useState(false)
  const t = useT()
  const [check, setCheck] = useState<ImportCheck | null>(null)
  const [result, setResult] = useState<{ created: number; updated: number; skipped: number } | null>(null)
  const tagNames = useQuery({ queryKey: ["tags", "names"], queryFn: tagsApi.names })

  const headers = rows[0] ?? []
  const body = useMemo(() => rows.slice(1), [rows])

  const load = async (f: File) => {
    const isXlsx = /\.xlsx$/i.test(f.name)
    if (!isXlsx && !/\.(csv|txt)$/i.test(f.name)) return toast.error(t("Upload a .csv or .xlsx file. Older .xls workbooks: save them as .xlsx or CSV first."))
    let parsed: string[][]
    try {
      parsed = isXlsx ? await parseXlsx(f) : parseCsv((await f.text()).replace(/^\uFEFF/, ""))
    } catch (e) {
      return toast.error(t(errorMessage(e)))
    }
    parsed = parsed.filter((r, i) => i === 0 || r.some((x) => (x ?? "").trim() !== ""))
    if (parsed.length < 2) return toast.error(t("That file has no rows below the header."))
    if (parsed.length - 1 > MAX_ROWS)
      return toast.error(t("That file has {n} rows. Import up to {max} rows at a time; split the file and import each part.", { n: (parsed.length - 1).toLocaleString(), max: MAX_ROWS.toLocaleString() }))
    setFile(f.name)
    setRows(parsed)
    setMap(parsed[0].map(guess))
    setStep(1)
  }

  const contacts = useMemo<ContactBody[]>(() => {
    return body.map((r) => {
      const c: ContactBody = { name: "", contact_no: "", country_code: cc, tags: [...tags], attributes: [], allow_campaign: true }
      map.forEach((t, i) => {
        const v = (r[i] ?? "").trim()
        if (!v || t === "ignore") return
        if (t === "name") c.name = v
        else if (t === "phone") {
          // International numbers (+44…, 0044…) are split by the API; others use the default country code.
          if (/^\s*(\+|00)/.test(v)) {
            c.contact_no = v
            c.country_code = undefined
          } else c.contact_no = v.replace(/\D/g, "")
        }
        else if (t === "email") c.email = v
        else if (t === "source") c.source = v
        else if (t === "tags") c.tags = [...(c.tags ?? []), ...v.split(/[;,|]/).map((x) => x.trim()).filter(Boolean)]
        else if (t.startsWith("attr:")) c.attributes!.push({ key: t.slice(5), value: v })
      })
      if (!c.name) c.name = ""
      return c
    })
  }, [body, map, cc, tags])

  const validate = async () => {
    if (!map.includes("phone")) return toast.error(t("Match one column to WhatsApp number."))
    setBusy(true)
    try {
      setCheck((await contactsApi.importValidate({ contacts })) as ImportCheck)
      setStep(2)
    } catch (e) {
      toast.error(errorMessage(e))
    } finally {
      setBusy(false)
    }
  }

  const run = async () => {
    setBusy(true)
    try {
      setResult(await contactsApi.import({ contacts, tags, update_existing: update }))
      setStep(3)
    } catch (e) {
      toast.error(errorMessage(e))
    } finally {
      setBusy(false)
    }
  }

  return (
    <>
      <PageHeader title="Import contacts" description="Upload a CSV or Excel (.xlsx) file with at least a phone number column.">
        <ContactsNav />
      </PageHeader>

      <ol className="mb-6 flex flex-wrap items-center gap-2" aria-label={t("Import steps")}>
        {STEPS.map((s, i) => (
          <li key={s} className="flex items-center gap-2">
            <span
              className={cn(
                "flex size-7 items-center justify-center rounded-full text-xs font-semibold transition-colors",
                i < step ? "bg-primary text-primary-fg" : i === step ? "bg-primary-soft text-primary-strong ring-2 ring-primary" : "bg-surface-2 text-muted",
              )}
            >
              {i < step ? "✓" : i + 1}
            </span>
            <span className={cn("text-sm", i === step ? "font-medium" : "text-muted")}>{t(s)}</span>
            {i < STEPS.length - 1 && <span className="mx-1 h-px w-8 bg-border" />}
          </li>
        ))}
      </ol>

      <AnimatePresence mode="wait">
        <motion.div key={step} initial={{ opacity: 0, x: 16 }} animate={{ opacity: 1, x: 0 }} exit={{ opacity: 0, x: -16 }} transition={{ duration: 0.22 }}>
          {step === 0 && (
            <label
              onDragOver={(e) => {
                e.preventDefault()
                setDrag(true)
              }}
              onDragLeave={() => setDrag(false)}
              onDrop={(e) => {
                e.preventDefault()
                setDrag(false)
                const f = e.dataTransfer.files[0]
                if (f) void load(f)
              }}
              className={cn(
                "flex cursor-pointer flex-col items-center justify-center gap-3 rounded-[var(--radius-xl)] border-2 border-dashed bg-surface px-6 py-16 text-center transition-colors",
                drag ? "border-primary bg-primary-soft/40" : "border-border hover:border-primary/50",
              )}
            >
              <motion.span animate={drag ? { y: -6, scale: 1.08 } : { y: 0, scale: 1 }} className="flex size-14 items-center justify-center rounded-2xl bg-primary-soft text-primary">
                <UploadCloud className="size-7" />
              </motion.span>
              <span className="font-display text-lg font-semibold"><T>Drop your CSV or Excel (.xlsx) file here, or click to choose</T></span>
              <span className="max-w-md text-sm text-muted">
                {t("The first row must be the column names. Include country codes (like +44) or set a default on the next step. Up to {n} rows per file.", { n: MAX_ROWS.toLocaleString() })}
              </span>
              <input
                type="file"
                accept=".csv,text/csv,.xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"
                hidden onChange={(e) => e.target.files?.[0] && load(e.target.files[0])} />
            </label>
          )}

          {step === 1 && (
            <Card>
              <CardBody className="space-y-5">
                <div className="flex items-center gap-2 text-sm text-muted">
                  <FileSpreadsheet className="size-4 text-primary" /> {file}: {t("{n} rows", { n: body.length.toLocaleString() })}
                </div>
                <div className="overflow-x-auto rounded-xl border border-border">
                  <table className="w-full min-w-[600px] text-sm">
                    <thead className="bg-surface-2/50 text-left text-xs text-muted">
                      <tr>
                        <th className="px-3 py-2"><T>Column in file</T></th>
                        <th className="px-3 py-2"><T>Sample</T></th>
                        <th className="px-3 py-2"><T>Import as</T></th>
                      </tr>
                    </thead>
                    <tbody>
                      {headers.map((h, i) => (
                        <tr key={i} className="border-t border-border">
                          <td className="px-3 py-2 font-medium">{h || t("Column {n}", { n: i + 1 })}</td>
                          <td className="max-w-[220px] truncate px-3 py-2 text-muted">{body[0]?.[i]}</td>
                          <td className="px-3 py-2">
                            <Select
                              aria-label={t("Import {name} as", { name: h })}
                              value={map[i]}
                              onChange={(e) => setMap(map.map((m, j) => (j === i ? (e.target.value as Target) : m)))}
                              className="h-9"
                            >
                              <option value="name">Name</option>
                              <option value="phone">WhatsApp number</option>
                              <option value="email">Email</option>
                              <option value="tags">Tags</option>
                              <option value="source">Source</option>
                              <option value={`attr:${h}`}>Attribute: {h}</option>
                              <option value="ignore">Don&apos;t import</option>
                            </Select>
                          </td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
                <div className="grid grid-cols-1 gap-4 md:grid-cols-[160px_1fr]">
                  <Field label="Default country code" hint="For numbers without +">
                    <Input value={cc} onChange={(e) => setCc(e.target.value.replace(/\D/g, ""))} />
                  </Field>
                  <Field label="Tag everyone in this import">
                    <ChipInput value={tags} onChange={setTags} suggestions={Array.isArray(tagNames.data) ? tagNames.data : []} placeholder={t("e.g. expo-2026")} />
                  </Field>
                </div>
                <label className="flex items-center gap-3 text-sm">
                  <Switch checked={update} onCheckedChange={setUpdate} label={t("Update existing contacts")} />
                  <T>Update contacts that already exist (matched by number)</T>
                </label>
                <div className="flex justify-between">
                  <Button variant="ghost" onClick={() => setStep(0)}>
                    Choose another file
                  </Button>
                  <Button loading={busy} onClick={validate}>
                    {t("Check {n} rows", { n: body.length.toLocaleString() })}
                  </Button>
                </div>
              </CardBody>
            </Card>
          )}

          {step === 2 && check && (
            <Card>
              <CardBody className="space-y-5">
                <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
                  {[
                    { label: "New contacts", value: check.new, cls: "text-success" },
                    {
                      label: update ? "Already in your contacts (will be updated)" : "Already in your contacts (left as they are)",
                      value: check.existing,
                      cls: "text-info",
                    },
                    { label: "Repeated rows in this file (skipped)", value: check.duplicates, cls: "text-warning" },
                    { label: "Can't be imported", value: check.invalid, cls: "text-danger" },
                  ].map((s) => (
                    <div key={s.label} className="rounded-xl border border-border p-4">
                      <p className={cn("font-display text-3xl font-semibold tabular-nums", s.cls)}>
                        <AnimatedCounter value={s.value} />
                      </p>
                      <p className="text-sm text-muted">{t(s.label)}</p>
                    </div>
                  ))}
                </div>
                {!!check.errors?.length && (
                  <div className="rounded-xl bg-danger-soft/50 p-4 text-sm">
                    <p className="mb-2 flex items-center gap-2 font-medium text-danger">
                      <AlertTriangle className="size-4" /> <T>Rows that will be skipped</T>
                    </p>
                    <ul className="max-h-40 space-y-1 overflow-y-auto text-muted">
                      {check.errors.slice(0, 50).map((e) => (
                        <li key={e.row}>
                          {t("Row {n}:", { n: e.row })} {e.message}
                        </li>
                      ))}
                    </ul>
                  </div>
                )}
                <div className="flex justify-between">
                  <Button variant="ghost" onClick={() => setStep(1)}>
                    Back to matching
                  </Button>
                  <Button loading={busy} disabled={!check.valid} onClick={run}>
                    Import contacts
                  </Button>
                </div>
              </CardBody>
            </Card>
          )}

          {step === 3 && result && (
            <Card>
              <CardBody className="flex flex-col items-center gap-4 py-12 text-center">
                <motion.span initial={{ scale: 0, rotate: -30 }} animate={{ scale: 1, rotate: 0 }} transition={{ type: "spring", stiffness: 260, damping: 15 }}>
                  <CheckCircle2 className="size-14 text-success" />
                </motion.span>
                <div>
                  <h2 className="text-2xl font-semibold"><T>Import finished</T></h2>
                  <p className="mt-1 text-sm text-muted">
                    {t("{added} added, {updated} updated, {skipped} skipped.", { added: result.created.toLocaleString(), updated: result.updated.toLocaleString(), skipped: result.skipped.toLocaleString() })}
                  </p>
                </div>
                <div className="flex gap-2">
                  <Link href="/contacts" className={buttonClass("primary")}>
                    <T>View contacts</T>
                  </Link>
                  <Button
                    variant="outline"
                    onClick={() => {
                      setStep(0)
                      setRows([])
                      setCheck(null)
                      setResult(null)
                    }}
                  >
                    Import another file
                  </Button>
                </div>
              </CardBody>
            </Card>
          )}
        </motion.div>
      </AnimatePresence>
    </>
  )
}
