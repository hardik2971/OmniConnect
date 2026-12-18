"use client"

import { useState } from "react"
import Link from "next/link"
import { useQuery } from "@tanstack/react-query"
import { Check, Search } from "lucide-react"
import { contactsApi, segmentsApi, tagsApi } from "@/api/contacts.api"
import { Field, Input, Select } from "@/components/ui/input"
import { SkeletonRows } from "@/components/ui/skeleton"
import { Checkbox } from "@/components/ui/switch"
import { useDebounce } from "@/hooks/use-debounce"
import { T, useT } from "@/lib/i18n"
import { contactPhone } from "@/lib/phone"
import { cn, formatNumber } from "@/lib/utils"

export interface AudienceDraft {
  audience_type: "all_contacts" | "segment" | "tags" | "contact_list"
  segment_id: string
  tag_ids: string[]
  contact_ids: string[]
}

function ContactPicker({ value, onChange }: { value: string[]; onChange: (v: string[]) => void }) {
  const t = useT()
  const [search, setSearch] = useState("")
  const s = useDebounce(search, 300)
  const q = useQuery({ queryKey: ["contacts", "picker", s], queryFn: () => contactsApi.list({ search: s || undefined, per_page: 30, allow_campaign: true }) })
  return (
    <div className="rounded-xl border border-border">
      <div className="border-b border-border p-2">
        <Input icon={<Search />} value={search} onChange={(e) => setSearch(e.target.value)} placeholder="Search contacts" aria-label="Search contacts" className="h-9" />
      </div>
      <ul className="scrollbar-thin max-h-64 overflow-y-auto p-1">
        {q.isLoading && <SkeletonRows rows={3} className="p-2" />}
        {q.data?.items.map((c) => {
          const on = value.includes(c.id)
          return (
            <li key={c.id}>
              <label className="flex cursor-pointer items-center gap-3 rounded-lg px-2 py-1.5 hover:bg-surface-2">
                <Checkbox checked={on} onCheckedChange={(v) => onChange(v ? [...value, c.id] : value.filter((x) => x !== c.id))} label={c.name} />
                <span className="flex-1 truncate text-sm">{c.name}</span>
                <span className="text-xs text-muted tabular-nums">{contactPhone(c)}</span>
              </label>
            </li>
          )
        })}
      </ul>
      <p className="border-t border-border px-3 py-2 text-xs text-muted">{t("{count} selected", { count: value.length })}</p>
    </div>
  )
}

/** The segment, tags or people that belong to the chosen kind of audience. */
export function AudienceFields({ value: d, onChange }: { value: AudienceDraft; onChange: (patch: Partial<AudienceDraft>) => void }) {
  const t = useT()
  const segments = useQuery({ queryKey: ["segments", "all"], queryFn: () => segmentsApi.list({ per_page: 100 }), enabled: d.audience_type === "segment" })
  const tags = useQuery({ queryKey: ["tags", "options"], queryFn: tagsApi.options, enabled: d.audience_type === "tags" })
  if (d.audience_type === "segment")
    return (
      <Field label="Segment">
        <Select value={d.segment_id} onChange={(e) => onChange({ segment_id: e.target.value })}>
          <option value="">Choose a segment</option>
          {(segments.data?.items ?? []).map((s) => (
            <option key={s.id} value={s.id}>
              {s.name} ({formatNumber(s.contacts_count)})
            </option>
          ))}
        </Select>
      </Field>
    )
  if (d.audience_type === "contact_list") return <ContactPicker value={d.contact_ids} onChange={(contact_ids) => onChange({ contact_ids })} />
  if (d.audience_type !== "tags") return null
  return (
    <Field label="Tags" hint="Contacts with any of these tags are included.">
      {tags.isLoading ? (
        <SkeletonRows rows={2} />
      ) : !(tags.data ?? []).length ? (
        <p className="text-sm text-muted">
          <T>No tags yet. Add tags to contacts first, or</T>{" "}
          <Link href="/settings/tags" className="text-primary underline">
            <T>create tags</T>
          </Link>
          .
        </p>
      ) : (
        <div className="flex flex-wrap gap-2" role="group" aria-label={t("Tags")}>
          {(tags.data ?? []).map((t) => {
            const on = d.tag_ids.includes(t.id)
            return (
              <button
                key={t.id}
                type="button"
                aria-pressed={on}
                onClick={() => onChange({ tag_ids: on ? d.tag_ids.filter((x) => x !== t.id) : [...d.tag_ids, t.id] })}
                className={cn("inline-flex items-center gap-1 rounded-full border px-3 py-1 text-sm transition-colors", on ? "border-primary bg-primary-soft text-fg" : "border-border text-muted hover:border-primary/40")}
              >
                {on && <Check className="size-3.5" />}
                {t.name}
              </button>
            )
          })}
        </div>
      )}
    </Field>
  )
}
