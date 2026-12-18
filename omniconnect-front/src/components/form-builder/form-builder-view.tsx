"use client"

import { useEffect, useState } from "react"
import { useRouter, useSearchParams } from "next/navigation"
import { useQuery, useQueryClient } from "@tanstack/react-query"
import { Braces, Copy, LayoutTemplate, Plus, Send, Trash2 } from "lucide-react"
import { toast } from "sonner"
import { whatsappFlowsApi } from "@/api/automations.api"
import { Badge, StatusBadge } from "@/components/ui/badge"
import { Button } from "@/components/ui/button"
import { Card, CardBody, CardHeader } from "@/components/ui/card"
import { Dialog } from "@/components/ui/dialog"
import { Field, Input, Select, Textarea } from "@/components/ui/input"
import { Skeleton } from "@/components/ui/skeleton"
import { confirm } from "@/components/shared/confirm"
import { PageHeader } from "@/components/shared/page-header"
import { ErrorState } from "@/components/shared/states"
import { FormPreview } from "@/components/form-builder/form-preview"
import { JsonEditor } from "@/components/form-builder/json-editor"
import { QuestionCard } from "@/components/form-builder/question-card"
import {
  BLUEPRINTS,
  FIELD_TYPES,
  FORM_CATEGORIES,
  blankForm,
  fieldProblem,
  formFrom,
  isText,
  newField,
  newScreen,
  screensBody,
  type Blueprint,
  type FormField,
  type FormScreen,
  type FormState,
} from "@/components/form-builder/form-types"
import { errorMessage } from "@/lib/http"
import { useT } from "@/lib/i18n"
import { cn } from "@/lib/utils"
import type { WhatsAppFlow } from "@/types/models"

const LIST = "/automations/whatsapp-flows"
const snapshot = (s: FormState) => JSON.stringify([s.name, s.description, s.category, screensBody(s.screens)])

function BlueprintsDialog({ open, onClose, onPick }: { open: boolean; onClose: () => void; onPick: (b: Blueprint) => void }) {
  const t = useT()
  return (
    <Dialog open={open} onClose={onClose} size="lg" title="Start from an example" description="Pick one, then change the questions to fit.">
      <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
        {BLUEPRINTS.map((b) => (
          <button key={b.name} type="button" onClick={() => onPick(b)} className="rounded-xl border border-border p-4 text-left transition-colors hover:border-primary/50 hover:bg-primary-soft/40">
            <span className="flex items-center justify-between gap-2">
              <span className="font-medium">{t(b.name)}</span>
              <Badge>{t("{n} questions", { n: b.screens().reduce((n, s) => n + s.fields.length, 0) })}</Badge>
            </span>
            <span className="mt-1 block text-[13px] text-muted">{t(b.description)}</span>
          </button>
        ))}
      </div>
    </Dialog>
  )
}

/** `onReload` is called when the saved form changed outside the builder (JSON edit). */
function Builder({ flow, onReload }: { flow: WhatsAppFlow | null; onReload?: () => void }) {
  const t = useT()
  const router = useRouter()
  const qc = useQueryClient()
  const [s, setS] = useState<FormState>(() => (flow ? formFrom(flow) : blankForm()))
  const [saved, setSaved] = useState(() => snapshot(s))
  const [at, setAt] = useState(0)
  const [busy, setBusy] = useState<"save" | "publish" | "copy" | null>(null)
  const [checked, setChecked] = useState(false)
  const [nameError, setNameError] = useState("")
  const [dialog, setDialog] = useState<"blueprints" | "json" | null>(null)
  const locked = !!flow && flow.status !== "DRAFT"
  const dirty = !locked && snapshot(s) !== saved
  const screen = s.screens[Math.min(at, s.screens.length - 1)]
  const index = s.screens.indexOf(screen)
  const questions = s.screens.reduce((n, x) => n + x.fields.filter((f) => !isText(f.type)).length, 0)

  useEffect(() => {
    if (!dirty) return
    const warn = (e: BeforeUnloadEvent) => e.preventDefault()
    window.addEventListener("beforeunload", warn)
    return () => window.removeEventListener("beforeunload", warn)
  }, [dirty])

  /** Puts the server's answer in the cache, so this page and the list show the same form. */
  const keep = (r: WhatsAppFlow) => {
    qc.setQueryData(["whatsapp-flows", r.id], r)
    qc.invalidateQueries({ queryKey: ["whatsapp-flows"] })
  }

  const set = (p: Partial<FormState>) => setS((x) => ({ ...x, ...p }))
  const setScreen = (p: Partial<FormScreen>) => set({ screens: s.screens.map((x) => (x === screen ? { ...x, ...p } : x)) })
  const setField = (key: string, p: Partial<FormField>) => setScreen({ fields: screen.fields.map((f) => (f.key === key ? { ...f, ...p } : f)) })
  const move = (i: number, by: number) => {
    const fields = [...screen.fields]
    const [f] = fields.splice(i, 1)
    fields.splice(i + by, 0, f)
    setScreen({ fields })
  }

  const removeScreen = async () => {
    if (screen.fields.length && !(await confirm({ title: t("Delete screen {n}?", { n: index + 1 }), description: "Its questions are deleted too.", confirmLabel: "Delete", danger: true }))) return
    set({ screens: s.screens.filter((x) => x !== screen) })
    setAt(Math.max(0, index - 1))
  }

  const pick = async (b: Blueprint) => {
    setDialog(null)
    if (s.screens.some((x) => x.fields.length) && !(await confirm({ title: t("Use “{name}”?", { name: t(b.name) }), description: "It replaces the questions you have now.", confirmLabel: "Replace" }))) return
    set({ name: s.name.trim() ? s.name : b.name, category: b.category, screens: b.screens() })
    setAt(0)
    setChecked(false)
  }

  const save = async (publish: boolean) => {
    setNameError("")
    if (!s.name.trim()) return setNameError("Give the form a name.")
    if (publish) {
      setChecked(true)
      if (!questions) return toast.error(t("Add at least one question."))
      const bad = s.screens.findIndex((x) => x.fields.some(fieldProblem))
      if (bad >= 0) {
        setAt(bad)
        return toast.error(t("Finish the marked questions on screen {n} first.", { n: bad + 1 }))
      }
      if (!(await confirm({ title: t("Publish {name}?", { name: s.name.trim() }), description: "It can then be sent to customers. A published form can't be changed, but you can copy it and change the copy.", confirmLabel: "Publish" }))) return
    } else if (flow?.custom_json && !(await confirm({ title: "Replace the JSON version?", description: "This form was written as JSON or in Meta. Saving here keeps only what you see in the builder.", confirmLabel: "Replace" }))) return

    // Publishing an untouched JSON form must send that JSON, not the simplified screens.
    const keepJson = flow?.custom_json && !dirty
    const body = {
      name: s.name.trim(),
      description: s.description.trim() || null,
      categories: [s.category],
      ...(keepJson ? {} : { screens: screensBody(s.screens) }),
    }
    setBusy(publish ? "publish" : "save")
    // Saved first, then published: if WhatsApp refuses the form, the draft is safe.
    let draft = flow
    try {
      draft = (flow ? await whatsappFlowsApi.update(flow.id, body) : await whatsappFlowsApi.create(body)) as WhatsAppFlow
      setSaved(snapshot(s))
      keep(draft)
      if (publish) keep((await whatsappFlowsApi.update(draft.id, { status: "PUBLISHED" })) as WhatsAppFlow)
      toast.success(t(publish ? "Form published" : "Form saved"))
      if (publish) router.push(LIST)
    } catch (e) {
      toast.error(errorMessage(e))
    } finally {
      setBusy(null)
      if (!flow && draft && !publish) router.replace(`${LIST}/edit?id=${draft.id}`)
    }
  }

  const copy = async () => {
    setBusy("copy")
    try {
      const made = await whatsappFlowsApi.duplicate(flow!.id)
      qc.invalidateQueries({ queryKey: ["whatsapp-flows"] })
      toast.success(t("Copied as a draft"))
      router.push(`${LIST}/edit?id=${made.id}`)
    } catch (e) {
      toast.error(errorMessage(e))
      setBusy(null)
    }
  }

  return (
    <>
      <PageHeader
        back={LIST}
        title={
          <span className="flex flex-wrap items-center gap-3">
            {flow ? (locked ? flow.name : t("Edit form")) : t("New form")} {flow && <StatusBadge status={flow.status.toLowerCase()} />}
          </span>
        }
        description={dirty ? "You have unsaved changes." : "Customers fill this in without leaving WhatsApp."}
        actions={
          <>
            {flow && (
              <Button variant="ghost" onClick={() => setDialog("json")}>
                <Braces /> JSON
              </Button>
            )}
            {locked ? (
              <Button loading={busy === "copy"} onClick={copy}>
                <Copy /> Copy and edit
              </Button>
            ) : (
              <>
                <Button variant="ghost" onClick={() => setDialog("blueprints")}>
                  <LayoutTemplate /> Examples
                </Button>
                <Button variant="outline" loading={busy === "save"} disabled={!!busy || (!!flow && !dirty)} onClick={() => save(false)}>
                  Save draft
                </Button>
                <Button loading={busy === "publish"} disabled={!!busy} onClick={() => save(true)}>
                  <Send /> Publish
                </Button>
              </>
            )}
          </>
        }
      />
      {locked && (
        <p className="mb-5 rounded-lg bg-warning-soft p-3 text-sm text-warning">
          {t(flow.status === "DEPRECATED" ? "Meta retired this form, so it can't be changed." : "This form is live, so it can't be changed.")} {t("Copy it to make a new version.")}
        </p>
      )}
      {!locked && flow?.custom_json && (
        <p className="mb-5 rounded-lg bg-warning-soft p-3 text-sm text-warning">{t("This form was written as JSON or in Meta. Parts this builder doesn't know aren't shown, and saving here removes them.")}</p>
      )}
      <div className="grid grid-cols-1 gap-6 lg:grid-cols-[1fr_320px]">
        <div className="min-w-0 space-y-5">
          <Card>
            <CardHeader title="About this form" />
            <CardBody className="grid grid-cols-1 gap-4 sm:grid-cols-2">
              <Field label="Name" htmlFor="form-name" error={nameError} hint={`${s.name.length}/100`} required>
                <Input id="form-name" maxLength={100} value={s.name} disabled={locked} placeholder="Book a visit" onChange={(e) => set({ name: e.target.value })} />
              </Field>
              <Field label="Category" htmlFor="form-category">
                <Select id="form-category" value={s.category} disabled={locked} onChange={(e) => set({ category: e.target.value })}>
                  {FORM_CATEGORIES.map((c) => (
                    <option key={c.value} value={c.value}>
                      {c.label}
                    </option>
                  ))}
                </Select>
              </Field>
              <Field label="Note for your team" htmlFor="form-note" hint="Customers don't see this." className="sm:col-span-2">
                <Textarea id="form-note" className="min-h-[60px]" maxLength={500} value={s.description} disabled={locked} onChange={(e) => set({ description: e.target.value })} />
              </Field>
            </CardBody>
          </Card>

          <Card>
            <CardHeader title="Screens" description="Customers go through them in order." />
            <CardBody className="space-y-4">
              <div className="flex flex-wrap items-center gap-1.5" role="tablist" aria-label={t("Screens")}>
                {s.screens.map((x, i) => (
                  <button
                    key={x.key}
                    type="button"
                    role="tab"
                    aria-selected={x === screen}
                    onClick={() => setAt(i)}
                    className={cn(
                      "h-9 max-w-44 truncate rounded-lg border px-3 text-[13px] font-medium transition-colors",
                      x === screen ? "border-primary bg-primary-soft text-primary-strong" : "border-border text-muted hover:text-fg",
                      checked && x.fields.some(fieldProblem) && "border-danger",
                    )}
                  >
                    {i + 1}. {x.title || t("Untitled")}
                  </button>
                ))}
                {!locked && s.screens.length < 50 && (
                  <Button
                    variant="ghost"
                    size="sm"
                    onClick={() => {
                      set({ screens: [...s.screens, newScreen()] })
                      setAt(s.screens.length)
                    }}
                  >
                    <Plus /> Add screen
                  </Button>
                )}
                {!locked && s.screens.length > 1 && (
                  <Button variant="ghost" size="sm" className="ml-auto" onClick={removeScreen}>
                    <Trash2 /> Delete screen
                  </Button>
                )}
              </div>
              <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <Field label="Title" htmlFor="screen-title" hint={`${screen.title.length}/80`}>
                  <Input id="screen-title" maxLength={80} value={screen.title} disabled={locked} placeholder={s.name || t("Your details")} onChange={(e) => setScreen({ title: e.target.value })} />
                </Field>
                <Field label="Button" htmlFor="screen-button" hint="At the bottom of the screen">
                  <Input id="screen-button" maxLength={35} value={screen.button_label} disabled={locked} placeholder={index === s.screens.length - 1 ? "Submit" : "Continue"} onChange={(e) => setScreen({ button_label: e.target.value })} />
                </Field>
                <Field label="Line under the title" htmlFor="screen-subtitle" className="sm:col-span-2">
                  <Input id="screen-subtitle" maxLength={80} value={screen.subtitle} disabled={locked} placeholder="Optional" onChange={(e) => setScreen({ subtitle: e.target.value })} />
                </Field>
              </div>

              <div className="space-y-3">
                {screen.fields.map((f, i) => (
                  <QuestionCard
                    key={f.key}
                    field={f}
                    index={i}
                    count={screen.fields.length}
                    locked={locked}
                    showProblem={checked}
                    onChange={(p) => setField(f.key, p)}
                    onMove={(by) => move(i, by)}
                    onCopy={() => setScreen({ fields: [...screen.fields.slice(0, i + 1), newField(f.type, f), ...screen.fields.slice(i + 1)] })}
                    onRemove={() => setScreen({ fields: screen.fields.filter((x) => x !== f) })}
                  />
                ))}
              </div>

              {!locked && screen.fields.length < 50 && (
                <div>
                  <p className="mb-2 text-[13px] font-medium">{t("Add a question")}</p>
                  <div className="grid grid-cols-2 gap-2 sm:grid-cols-3 xl:grid-cols-5">
                    {FIELD_TYPES.map(({ type, label, caption, icon: Icon }) => (
                      <button
                        key={type}
                        type="button"
                        onClick={() => setScreen({ fields: [...screen.fields, newField(type)] })}
                        className="flex items-center gap-2 rounded-xl border border-border px-3 py-2 text-left transition-colors hover:border-primary/50 hover:bg-primary-soft/40"
                      >
                        <Icon className="size-4 shrink-0 text-primary" />
                        <span className="min-w-0">
                          <span className="block truncate text-[13px] font-medium">{t(label)}</span>
                          <span className="block truncate text-[11px] text-muted">{t(caption)}</span>
                        </span>
                      </button>
                    ))}
                  </div>
                </div>
              )}
            </CardBody>
          </Card>
        </div>
        <aside className="lg:sticky lg:top-24 lg:self-start">
          <p className="mb-3 text-center text-[13px] text-muted">
            {t("Preview, screen {n} of {total}", { n: index + 1, total: s.screens.length })}
          </p>
          <FormPreview screen={screen} name={s.name} last={index === s.screens.length - 1} />
        </aside>
      </div>
      <BlueprintsDialog open={dialog === "blueprints"} onClose={() => setDialog(null)} onPick={pick} />
      {flow && dialog === "json" && (
        <JsonEditor
          flow={flow}
          onClose={() => setDialog(null)}
          onSaved={(r) => {
            keep(r)
            onReload?.()
          }}
        />
      )}
    </>
  )
}

export function FormBuilderView() {
  const id = useSearchParams().get("id")
  const [version, setVersion] = useState(0)
  // Nothing is kept after leaving the page, so the builder never starts from an old copy.
  const q = useQuery({ queryKey: ["whatsapp-flows", id], queryFn: () => whatsappFlowsApi.get(id!), enabled: !!id, gcTime: 0 })

  if (!id) return <Builder key="new" flow={null} />
  if (q.error) return <ErrorState error={q.error} onRetry={() => q.refetch()} />
  if (!q.data)
    return (
      <div className="space-y-4">
        <Skeleton className="h-10 w-64" />
        <Skeleton className="h-64 w-full" />
      </div>
    )
  return <Builder key={`${id}:${version}`} flow={q.data} onReload={() => setVersion((v) => v + 1)} />
}
