"use client"

import { useEffect, useMemo } from "react"
import { Controller, useForm } from "react-hook-form"
import { zodResolver } from "@hookform/resolvers/zod"
import { z } from "zod"
import { Button } from "@/components/ui/button"
import { Dialog } from "@/components/ui/dialog"
import { Field, Input, Select, Textarea } from "@/components/ui/input"
import { Switch } from "@/components/ui/switch"
import { ChipInput } from "@/components/shared/chip-input"
import { AttachmentField } from "@/components/shared/media-field"
import type { UploadedMedia } from "@/types/models"
import { toast } from "sonner"
import { ApiError, errorMessage } from "@/lib/http"
import { translate, useT } from "@/lib/i18n"
import { cn } from "@/lib/utils"

export type FieldType =
  | "text" | "email" | "url" | "password" | "number" | "textarea" | "select"
  | "switch" | "chips" | "multiselect" | "date" | "datetime" | "color" | "tel" | "time"
  /** One uploaded file (value: the stored file or null); `accept` limits what can be picked. */
  | "file"

export interface FieldDef {
  name: string
  label: string
  type?: FieldType
  required?: boolean
  placeholder?: string
  hint?: string
  options?: { value: string; label: string }[]
  suggestions?: string[]
  /** Spans both columns in the 2-column layout. */
  full?: boolean
  min?: number
  max?: number
  defaultValue?: unknown
  /** "file": accepted types for the file picker. */
  accept?: string
  /** "file": upload folder. */
  folder?: string
  /** Render the field only while this returns true for the current form values. */
  showWhen?: (values: Record<string, unknown>) => boolean
}

type Values = Record<string, unknown>

function buildSchema(fields: FieldDef[]) {
  const shape: Record<string, z.ZodType> = {}
  for (const f of fields) {
    const t = f.type ?? "text"
    let s: z.ZodType
    if (t === "switch") s = z.boolean()
    else if (t === "file") s = f.required ? z.custom((v) => !!v, translate("{field} is required", { field: translate(f.label) })) : z.unknown()
    else if (t === "chips" || t === "multiselect") {
      const arr = z.array(z.string())
      s = f.required ? arr.min(1, translate("Add at least one {field}", { field: translate(f.label).toLowerCase() })) : arr
    } else if (t === "number") {
      let n = z.coerce.number({ message: translate("{field} must be a number", { field: translate(f.label) }) })
      if (f.min !== undefined) n = n.min(f.min)
      if (f.max !== undefined) n = n.max(f.max)
      // "" first: coerce.number("") is 0, which would turn an empty optional number into 0 instead of null.
      s = f.required ? n : z.union([z.literal(""), n]).optional()
    } else {
      let str = z.string()
      if (t === "email") str = str.email("Enter a valid email address")
      if (t === "url") str = str.url("Enter a full URL, including https://")
      if (f.max) str = str.max(f.max)
      s = f.required ? str.min(1, translate("{field} is required", { field: translate(f.label) })) : z.union([str, z.literal("")]).optional()
    }
    shape[f.name] = s
  }
  return z.object(shape)
}

function defaultsFor(fields: FieldDef[], initial?: Values | null): Values {
  const out: Values = {}
  for (const f of fields) {
    const t = f.type ?? "text"
    const v = initial?.[f.name] ?? f.defaultValue
    if (t === "switch") out[f.name] = Boolean(v ?? false)
    else if (t === "file") out[f.name] = v ?? null
    else if (t === "chips" || t === "multiselect") out[f.name] = Array.isArray(v) ? v : []
    else if (t === "datetime" && typeof v === "string") out[f.name] = v.slice(0, 16)
    else if (t === "date" && typeof v === "string") out[f.name] = v.slice(0, 10)
    else out[f.name] = v ?? ""
  }
  return out
}

export function ResourceFormFields({
  fields,
  form,
}: {
  fields: FieldDef[]
  form: ReturnType<typeof useForm<Values>>
}) {
  const t_ = useT()
  const { register, control, formState } = form
  const conditional = fields.some((f) => f.showWhen)
  const values = conditional ? form.watch() : {}
  return (
    <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
      {fields.map((f) => {
        if (f.showWhen && !f.showWhen(values)) return null
        const t = f.type ?? "text"
        const err = formState.errors[f.name]?.message as string | undefined
        const full = f.full || t === "textarea" || t === "chips" || t === "multiselect" || fields.length < 3
        const id = `f-${f.name}`
        let control_: React.ReactNode
        if (t === "textarea") control_ = <Textarea id={id} placeholder={f.placeholder} aria-invalid={!!err} {...register(f.name)} />
        else if (t === "select")
          control_ = (
            <Select id={id} aria-invalid={!!err} {...register(f.name)}>
              <option value="">{f.placeholder ?? "Select…"}</option>
              {f.options?.map((o) => (
                <option key={o.value} value={o.value}>
                  {o.label}
                </option>
              ))}
            </Select>
          )
        else if (t === "switch")
          control_ = (
            <Controller
              control={control}
              name={f.name}
              render={({ field }) => (
                <div className="flex h-10 items-center">
                  <Switch id={id} label={f.label} checked={Boolean(field.value)} onCheckedChange={field.onChange} />
                </div>
              )}
            />
          )
        else if (t === "file")
          control_ = (
            <Controller
              control={control}
              name={f.name}
              render={({ field }) => (
                <AttachmentField label={f.label} accept={f.accept} folder={f.folder} value={(field.value as UploadedMedia | null) ?? null} onChange={field.onChange} />
              )}
            />
          )
        else if (t === "chips")
          control_ = (
            <Controller
              control={control}
              name={f.name}
              render={({ field }) => (
                <ChipInput value={(field.value as string[]) ?? []} onChange={field.onChange} placeholder={f.placeholder} suggestions={f.suggestions} />
              )}
            />
          )
        else if (t === "multiselect")
          control_ = (
            <Controller
              control={control}
              name={f.name}
              render={({ field }) => {
                const v = (field.value as string[]) ?? []
                return (
                  <div className="flex flex-wrap gap-1.5">
                    {f.options?.map((o) => {
                      const on = v.includes(o.value)
                      return (
                        <button
                          type="button"
                          key={o.value}
                          aria-pressed={on}
                          onClick={() => field.onChange(on ? v.filter((x) => x !== o.value) : [...v, o.value])}
                          className={cn(
                            "rounded-lg border px-2.5 py-1 text-[13px] transition-colors",
                            on ? "border-primary bg-primary-soft text-primary-strong" : "border-border text-muted hover:text-fg",
                          )}
                        >
                          {t_(o.label)}
                        </button>
                      )
                    })}
                  </div>
                )
              }}
            />
          )
        else
          control_ = (
            <Input
              id={id}
              type={t === "datetime" ? "datetime-local" : t}
              placeholder={f.placeholder}
              aria-invalid={!!err}
              {...register(f.name)}
            />
          )
        return (
          <Field key={f.name} label={f.label} hint={f.hint} error={err} htmlFor={id} required={f.required} className={full ? "sm:col-span-2" : undefined}>
            {control_}
          </Field>
        )
      })}
    </div>
  )
}

/** Config-driven create/edit dialog. Server 422 field errors land on their inputs. */
export function ResourceFormDialog({
  open,
  onClose,
  title,
  description,
  fields,
  initial,
  onSubmit,
  submitLabel = "Save",
  size = "md",
}: {
  open: boolean
  onClose: () => void
  title: string
  description?: string
  fields: FieldDef[]
  initial?: Values | null
  onSubmit: (values: Values) => Promise<unknown>
  submitLabel?: string
  size?: "sm" | "md" | "lg"
}) {
  const schema = useMemo(() => buildSchema(fields), [fields])
  const form = useForm<Values>({ resolver: zodResolver(schema) as never, defaultValues: defaultsFor(fields, initial) })

  useEffect(() => {
    if (open) form.reset(defaultsFor(fields, initial))
  }, [open, initial, fields, form])

  const submit = form.handleSubmit(async (values) => {
    const cleaned: Values = {}
    for (const [k, v] of Object.entries(values)) cleaned[k] = v === "" ? null : v
    try {
      await onSubmit(cleaned)
      onClose()
    } catch (e) {
      if (e instanceof ApiError && e.errors) {
        for (const [k, msgs] of Object.entries(e.errors)) form.setError(k, { message: msgs[0] })
      } else if (!(e instanceof ApiError)) {
        toast.error(errorMessage(e))
      }
    }
  })

  return (
    <Dialog
      open={open}
      onClose={onClose}
      title={title}
      description={description}
      size={size}
      footer={
        <>
          <Button variant="ghost" onClick={onClose}>
            Cancel
          </Button>
          <Button onClick={submit} loading={form.formState.isSubmitting}>
            {submitLabel}
          </Button>
        </>
      }
    >
      <form
        onSubmit={(e) => {
          e.preventDefault()
          void submit()
        }}
      >
        <ResourceFormFields fields={fields} form={form} />
        <button type="submit" hidden />
      </form>
    </Dialog>
  )
}
