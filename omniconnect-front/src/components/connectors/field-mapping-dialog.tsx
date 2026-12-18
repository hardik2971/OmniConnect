"use client"

import { useState } from "react"
import { useQuery } from "@tanstack/react-query"
import { ArrowRight, Columns3, Plus, RotateCcw, Trash2 } from "lucide-react"
import { crmMappingApi, type CrmFieldMapRow, type CrmFieldMapping, type CrmProvider } from "@/api/connectors.api"
import { Badge } from "@/components/ui/badge"
import { Button } from "@/components/ui/button"
import { Dialog } from "@/components/ui/dialog"
import { Select } from "@/components/ui/input"
import { Skeleton } from "@/components/ui/skeleton"
import { useMutate } from "@/hooks/use-mutate"
import { ApiError, errorMessage } from "@/lib/http"
import { useT } from "@/lib/i18n"

const sameRows = (a: CrmFieldMapRow[], b: CrmFieldMapRow[]) => JSON.stringify(a) === JSON.stringify(b)

function MappingEditor({ data, name, onReconnect, onClose }: { data: CrmFieldMapping; name: string; onReconnect: () => void; onClose: () => void }) {
  const t = useT()
  const [rows, setRows] = useState<CrmFieldMapRow[]>(data.mapping)
  const [error, setError] = useState<string | null>(null)
  const save = useMutate((m: CrmFieldMapRow[] | null) => crmMappingApi.save(data.provider, m), {
    success: "Field mapping saved",
    invalidate: [["crm-field-mapping", data.provider]],
    onSuccess: onClose,
    silent: true,
  })
  const fields = data.crm_fields
  const canEdit = fields.length > 0
  const set = (i: number, patch: Partial<CrmFieldMapRow>) => setRows((r) => r.map((x, j) => (j === i ? { ...x, ...patch } : x)))
  const label = (key: string) => data.our_fields.find((f) => f.key === key)?.label ?? key
  const required = fields.filter((f) => f.required && !rows.some((r) => r.target === f.name))
  const identityMissing = !rows.some((r) => data.identity_fields.includes(r.source))
  const submit = (m: CrmFieldMapRow[] | null) => {
    setError(null)
    save.mutate(m, {
      onError: (e) => setError(e instanceof ApiError && e.errors ? Object.values(e.errors)[0][0] : errorMessage(e)),
    })
  }

  return (
    <Dialog
      open
      onClose={onClose}
      title={t("Map fields for {name}", { name })}
      description="Choose which contact field fills which field there. Contacts sent from now on use this."
      size="lg"
      footer={
        <>
          {!data.is_default && (
            <Button variant="ghost" className="mr-auto" loading={save.isPending && save.variables === null} onClick={() => submit(null)}>
              <RotateCcw /> Use the standard fields
            </Button>
          )}
          <Button variant="ghost" onClick={onClose}>
            Cancel
          </Button>
          <Button disabled={!canEdit || rows.length === 0 || sameRows(rows, data.mapping)} loading={save.isPending && save.variables !== null} onClick={() => submit(rows)}>
            Save mapping
          </Button>
        </>
      }
    >
      <div className="space-y-4">
        {data.fields_error && (
          <div role="alert" className="flex flex-wrap items-center gap-3 rounded-lg bg-warning-soft px-3 py-2 text-sm text-warning">
            <span className="flex-1">{t(data.fields_error)}</span>
            {data.needs_reconnect && (
              <Button size="sm" variant="outline" onClick={onReconnect}>
                {t("Connect {name} again", { name })}
              </Button>
            )}
          </div>
        )}
        {error && (
          <p role="alert" className="rounded-lg bg-danger-soft px-3 py-2 text-sm text-danger">
            {t(error)}
          </p>
        )}
        <div className="grid grid-cols-[1fr_auto_1fr_auto] items-center gap-x-2 gap-y-2">
          <span className="text-xs font-medium text-muted">{t("Contact field here")}</span>
          <span />
          <span className="text-xs font-medium text-muted">{t("Field in {name}", { name })}</span>
          <span />
          {rows.map((row, i) => (
            <div key={i} className="contents">
              <Select aria-label={t("Contact field")} className="h-9" value={row.source} disabled={!canEdit} onChange={(e) => set(i, { source: e.target.value })}>
                {!data.our_fields.some((f) => f.key === row.source) && <option value={row.source}>{row.source}</option>}
                <optgroup label={t("Contact fields")}>
                  {data.our_fields
                    .filter((f) => !f.custom)
                    .map((f) => (
                      <option key={f.key} value={f.key}>
                        {f.label}
                      </option>
                    ))}
                </optgroup>
                {data.our_fields.some((f) => f.custom) && (
                  <optgroup label={t("Custom attributes")}>
                    {data.our_fields
                      .filter((f) => f.custom)
                      .map((f) => (
                        <option key={f.key} value={f.key}>
                          {f.label}
                        </option>
                      ))}
                  </optgroup>
                )}
              </Select>
              <ArrowRight className="size-4 text-muted" aria-hidden />
              <Select aria-label={t("Field in {name}", { name })} className="h-9" value={row.target} disabled={!canEdit} onChange={(e) => set(i, { target: e.target.value })}>
                {!row.target && <option value="">{t("Choose a field")}</option>}
                {row.target && !fields.some((f) => f.name === row.target) && <option value={row.target}>{row.target}</option>}
                {fields.map((f) => (
                  <option key={f.name} value={f.name} disabled={f.name !== row.target && rows.some((r) => r.target === f.name)}>
                    {f.label}
                    {f.required ? ` (${t("required")})` : ""}
                  </option>
                ))}
              </Select>
              <Button variant="ghost" size="sm" aria-label={t("Remove this field")} disabled={!canEdit} onClick={() => setRows((r) => r.filter((_, j) => j !== i))}>
                <Trash2 />
              </Button>
            </div>
          ))}
        </div>
        <div className="flex flex-wrap items-center gap-2">
          <Button
            variant="outline"
            size="sm"
            disabled={!canEdit || rows.length >= 50}
            onClick={() => setRows((r) => [...r, { source: data.our_fields[0]?.key ?? "name", target: fields.find((f) => !r.some((x) => x.target === f.name))?.name ?? "" }])}
          >
            <Plus /> Add a field
          </Button>
          {data.is_default && <Badge tone="neutral">{t("Standard fields")}</Badge>}
        </div>
        <ul className="space-y-1 text-xs text-muted">
          {identityMissing && (
            <li className="text-danger">
              {t(data.identity_fields.length > 1 ? "Keep {fields} mapped: contacts are matched by them." : "Keep {fields} mapped: contacts are matched by it.", {
                fields: data.identity_fields.map(label).join(t(" or ")),
              })}
            </li>
          )}
          {required.map((f) => (
            <li key={f.name} className="text-danger">
              {t("{name} needs {field} on every contact.", { name, field: f.label })}
            </li>
          ))}
          <li>{t("Tags are sent as one list separated by commas. Empty fields are left as they are.")}</li>
        </ul>
      </div>
    </Dialog>
  )
}

/** "Map fields" button + dialog for one connected CRM. */
export function FieldMappingButton({ provider, name, onReconnect }: { provider: CrmProvider; name: string; onReconnect: () => void }) {
  const t = useT()
  const [open, setOpen] = useState(false)
  const q = useQuery({ queryKey: ["crm-field-mapping", provider], queryFn: () => crmMappingApi.get(provider), enabled: open, staleTime: 30_000 })
  return (
    <>
      <Button size="sm" variant="outline" onClick={() => setOpen(true)}>
        <Columns3 /> Map fields
      </Button>
      {open && q.data && <MappingEditor key={q.dataUpdatedAt} data={q.data} name={name} onReconnect={onReconnect} onClose={() => setOpen(false)} />}
      {open && !q.data && (
        <Dialog open onClose={() => setOpen(false)} title={t("Map fields for {name}", { name })} size="lg">
          {q.isError ? (
            <p role="alert" className="text-sm text-danger">
              {t(errorMessage(q.error))}
            </p>
          ) : (
            <div className="space-y-2">
              <Skeleton className="h-9 w-full" />
              <Skeleton className="h-9 w-full" />
              <Skeleton className="h-9 w-full" />
            </div>
          )}
        </Dialog>
      )}
    </>
  )
}
