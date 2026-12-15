"use client"

import { useEffect } from "react"
import { useForm } from "react-hook-form"
import { useQuery } from "@tanstack/react-query"
import { Save } from "lucide-react"
import { Button } from "@/components/ui/button"
import { Card, CardBody, CardHeader } from "@/components/ui/card"
import { Skeleton } from "@/components/ui/skeleton"
import { ErrorState } from "@/components/shared/states"
import { ResourceFormFields, type FieldDef } from "@/components/shared/resource-form"
import { useMutate } from "@/hooks/use-mutate"

type Values = Record<string, unknown>

/** Loads a settings object, renders it with field defs, and saves the whole object back. */
export function SettingsFormCard({
  title,
  description,
  queryKey,
  load,
  save,
  fields,
  toForm = (v) => v,
  toBody = (v) => v,
  successMessage = "Settings saved",
  footer,
}: {
  title: string
  description?: string
  queryKey: readonly unknown[]
  load: () => Promise<Values | null | undefined>
  save: (v: Values) => Promise<unknown>
  fields: FieldDef[]
  toForm?: (v: Values) => Values
  toBody?: (v: Values) => Values
  successMessage?: string
  footer?: React.ReactNode
}) {
  const q = useQuery({ queryKey, queryFn: load })
  const form = useForm<Values>({ defaultValues: {} })
  const m = useMutate((v: Values) => save(toBody(v)), { success: successMessage, invalidate: [queryKey] })

  useEffect(() => {
    if (q.data !== undefined) {
      const base = toForm(q.data ?? {})
      const vals: Values = {}
      for (const f of fields) {
        const v = base[f.name]
        if (f.type === "switch") vals[f.name] = Boolean(v ?? f.defaultValue ?? false)
        else if (f.type === "chips" || f.type === "multiselect") vals[f.name] = Array.isArray(v) ? v : []
        else vals[f.name] = v ?? f.defaultValue ?? ""
      }
      form.reset(vals)
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [q.data])

  return (
    <Card>
      <CardHeader title={title} description={description} />
      <CardBody>
        {q.isLoading ? (
          <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
            {fields.map((f) => (
              <Skeleton key={f.name} className="h-16" />
            ))}
          </div>
        ) : q.error ? (
          <ErrorState error={q.error} onRetry={() => q.refetch()} />
        ) : (
          <form
            onSubmit={form.handleSubmit((v) => m.mutate(v))}
            className="space-y-5"
          >
            <ResourceFormFields fields={fields} form={form} />
            <div className="flex items-center justify-end gap-2 border-t border-border pt-4">
              {footer}
              <Button type="submit" loading={m.isPending} disabled={!form.formState.isDirty && !m.isPending}>
                <Save /> Save changes
              </Button>
            </div>
          </form>
        )}
      </CardBody>
    </Card>
  )
}
