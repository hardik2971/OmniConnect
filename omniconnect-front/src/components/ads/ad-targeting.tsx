"use client"

import { useState } from "react"
import { useQuery } from "@tanstack/react-query"
import { MapPin, Search, X } from "lucide-react"
import { adBuilderApi, type AdAudienceRef, type AdInterest, type AdLocation, type AdPlacement } from "@/api/ads.api"
import { Field, Input, Select } from "@/components/ui/input"
import { Checkbox } from "@/components/ui/switch"
import { useDebounce } from "@/hooks/use-debounce"
import { errorMessage } from "@/lib/http"
import { T, useT } from "@/lib/i18n"
import { cn, formatNumber } from "@/lib/utils"
import { PLACEMENTS, placementsFor, type Plan, type SetForm } from "@/components/ads/ad-builder-model"

type ErrorOf = (path: string) => string | undefined

/** Distances Meta allows around a city, in km. */
const RADII = [17, 25, 40, 60, 80]

const range = (s?: { lower: number; upper: number } | null) => (s ? `${formatNumber(s.lower)} – ${formatNumber(s.upper)}` : null)

function Chip({ label, onRemove, children }: { label: string; onRemove: () => void; children?: React.ReactNode }) {
  const t = useT()
  return (
    <li className="inline-flex items-center gap-1.5 rounded-full bg-primary-soft py-1 pl-2.5 pr-1.5 text-xs font-medium text-primary-strong">
      <span>{label}</span>
      {children}
      <button type="button" onClick={onRemove} aria-label={t("Remove {name}", { name: label })} className="rounded-full p-0.5 hover:bg-surface">
        <X className="size-3" />
      </button>
    </li>
  )
}

/** A box that asks Meta's targeting search as you type, and lists what it finds to add. */
function SearchBox<R>({
  id,
  placeholder,
  search,
  queryKey,
  render,
  onPick,
  disabled,
}: {
  id: string
  placeholder: string
  search: (q: string) => Promise<R[]>
  queryKey: string
  render: (r: R) => { key: string; title: string; detail?: string | null }
  onPick: (r: R) => void
  disabled?: boolean
}) {
  const t = useT()
  const [q, setQ] = useState("")
  const term = useDebounce(q.trim(), 350)
  const found = useQuery({ queryKey: ["ads", "targeting", queryKey, term], queryFn: () => search(term), enabled: term.length >= 2, staleTime: 5 * 60_000 })
  const open = q.trim().length >= 2
  return (
    <div className="relative">
      <Search className="pointer-events-none absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted" />
      <Input id={id} className="pl-9" placeholder={t(placeholder)} value={q} onChange={(e) => setQ(e.target.value)} disabled={disabled} autoComplete="off" />
      {open && (
        <div className="absolute inset-x-0 top-full z-20 mt-1 max-h-64 overflow-auto rounded-xl border border-border bg-surface p-1 shadow-lg">
          {found.isFetching && !found.data ? (
            <p className="p-2 text-sm text-muted">
              <T>Searching…</T>
            </p>
          ) : found.error ? (
            <p className="p-2 text-sm text-danger">{errorMessage(found.error)}</p>
          ) : !found.data?.length ? (
            <p className="p-2 text-sm text-muted">
              <T>Nothing found</T>
            </p>
          ) : (
            found.data.map((r) => {
              const v = render(r)
              return (
                <button
                  key={v.key}
                  type="button"
                  className="flex w-full flex-col items-start rounded-lg px-2.5 py-1.5 text-left text-sm hover:bg-surface-2"
                  onClick={() => {
                    onPick(r)
                    setQ("")
                  }}
                >
                  <span className="font-medium">{v.title}</span>
                  {v.detail && <span className="text-xs text-muted">{v.detail}</span>}
                </button>
              )
            })
          )}
        </div>
      )}
    </div>
  )
}

/** Cities (with a distance around them) and regions. */
export function PlacesField({ set, at, err, onChange }: { set: SetForm; at: string; err: ErrorOf; onChange: (patch: Partial<SetForm>) => void }) {
  const t = useT()
  const id = `set-${set.key}-places`
  const add = (l: AdLocation) => {
    if (set.locations.length >= 50 || set.locations.some((x) => x.key === l.key && x.type === l.type)) return
    onChange({ locations: [...set.locations, { ...l, radius: null }] })
  }
  const update = (key: string, patch: Partial<AdLocation>) => onChange({ locations: set.locations.map((x) => (x.key === key ? { ...x, ...patch } : x)) })
  return (
    <Field label="Cities and regions" htmlFor={id} error={err(`${at}.locations`)} hint="A country that has a chosen city or region in it is left out, so the ads stay in that place." className="sm:col-span-2">
      <SearchBox<AdLocation>
        id={id}
        placeholder="Search a city or region…"
        queryKey="locations"
        search={adBuilderApi.searchLocations}
        render={(l) => ({ key: `${l.type}-${l.key}`, title: l.name, detail: [t(l.type === "city" ? "City" : "Region"), l.region, l.country_name].filter(Boolean).join(" · ") })}
        onPick={add}
      />
      {set.locations.length > 0 && (
        <ul className="mt-2 flex flex-wrap gap-1.5">
          {set.locations.map((l) => (
            <Chip key={`${l.type}-${l.key}`} label={l.country_code ? `${l.name}, ${l.country_code}` : l.name} onRemove={() => onChange({ locations: set.locations.filter((x) => x !== l) })}>
              <MapPin className="size-3" />
              {l.type === "city" && (
                <select
                  aria-label={t("Distance around {name}", { name: l.name })}
                  className="rounded bg-transparent text-xs"
                  value={l.radius ?? ""}
                  onChange={(e) => update(l.key, { radius: e.target.value ? Number(e.target.value) : null })}
                >
                  <option value="">{t("Meta's default")}</option>
                  {RADII.map((r) => (
                    <option key={r} value={r}>
                      {t("+{n} km", { n: String(r) })}
                    </option>
                  ))}
                </select>
              )}
            </Chip>
          ))}
        </ul>
      )}
    </Field>
  )
}

/** Interests from Meta's list. */
export function InterestsField({ set, at, err, onChange }: { set: SetForm; at: string; err: ErrorOf; onChange: (patch: Partial<SetForm>) => void }) {
  const id = `set-${set.key}-interests`
  const add = (i: AdInterest) => {
    if (set.interests.length >= 50 || set.interests.some((x) => x.id === i.id)) return
    onChange({ interests: [...set.interests, { id: i.id, name: i.name }] })
  }
  return (
    <Field label="Interests" htmlFor={id} error={err(`${at}.interests`)} hint="People interested in any of these. Leave empty to reach everyone in the places above." className="sm:col-span-2">
      <SearchBox<AdInterest>
        id={id}
        placeholder="Search interests, such as yoga or cricket…"
        queryKey="interests"
        search={adBuilderApi.searchInterests}
        render={(i) => ({ key: i.id, title: i.name, detail: [i.path?.slice(0, -1).join(" › "), range(i.audience)].filter(Boolean).join(" · ") })}
        onPick={add}
      />
      {set.interests.length > 0 && (
        <ul className="mt-2 flex flex-wrap gap-1.5">
          {set.interests.map((i) => (
            <Chip key={i.id} label={i.name} onRemove={() => onChange({ interests: set.interests.filter((x) => x.id !== i.id) })} />
          ))}
        </ul>
      )}
    </Field>
  )
}

function useAudiences(accountId: string) {
  return useQuery({ queryKey: ["ads", "audiences", accountId], queryFn: () => adBuilderApi.audiences(accountId), enabled: !!accountId, staleTime: 5 * 60_000 })
}

/** A saved audience of the ad account: its own targeting decides who sees the ads. */
export function SavedAudienceField({ plan, set, at, err, onChange }: { plan: Plan; set: SetForm; at: string; err: ErrorOf; onChange: (patch: Partial<SetForm>) => void }) {
  const t = useT()
  const audiences = useAudiences(plan.account_id)
  const id = `set-${set.key}-saved`
  const saved = audiences.data?.saved ?? []
  return (
    <Field
      label="Saved audience"
      htmlFor={id}
      error={err(`${at}.saved_audience_id`) ?? (audiences.error ? errorMessage(audiences.error) : undefined)}
      hint="One you saved in Meta Ads Manager. It decides places, ages, gender and interests."
      className="sm:col-span-2"
    >
      <Select id={id} value={set.saved_audience_id} onChange={(e) => onChange({ saved_audience_id: e.target.value })} disabled={!plan.account_id || audiences.isLoading}>
        <option value="">{audiences.isLoading ? t("Loading…") : t("None, choose who below")}</option>
        {saved.map((a) => (
          <option key={a.id} value={a.id}>
            {a.size ? `${a.name} (${range(a.size)})` : a.name}
          </option>
        ))}
        {set.saved_audience_id && !saved.some((a) => a.id === set.saved_audience_id) && <option value={set.saved_audience_id}>{set.saved_audience_id}</option>}
      </Select>
    </Field>
  )
}

/** Custom and lookalike audiences to include or leave out. */
export function CustomAudiencesFields({ plan, set, at, err, onChange }: { plan: Plan; set: SetForm; at: string; err: ErrorOf; onChange: (patch: Partial<SetForm>) => void }) {
  const t = useT()
  const audiences = useAudiences(plan.account_id)
  const custom = audiences.data?.custom ?? []
  const used = new Set([...set.audiences, ...set.excluded_audiences].map((a) => a.id))
  const list = (field: "audiences" | "excluded_audiences", label: string, hint: string) => {
    const id = `set-${set.key}-${field}`
    const chosen: AdAudienceRef[] = set[field]
    return (
      <Field label={label} htmlFor={id} error={err(`${at}.${field}`)} hint={hint}>
        <Select
          id={id}
          value=""
          disabled={!plan.account_id || audiences.isLoading || chosen.length >= 20}
          onChange={(e) => {
            const a = custom.find((x) => x.id === e.target.value)
            if (a) onChange({ [field]: [...chosen, { id: a.id, name: a.name }] } as Partial<SetForm>)
          }}
        >
          <option value="">{audiences.isLoading ? t("Loading…") : custom.length ? t("Add an audience…") : t("No custom audiences in this account")}</option>
          {custom
            .filter((a) => !used.has(a.id))
            .map((a) => (
              <option key={a.id} value={a.id}>
                {`${a.name} · ${t(a.kind === "lookalike" ? "Lookalike" : "Custom")}`}
              </option>
            ))}
        </Select>
        {chosen.length > 0 && (
          <ul className="mt-2 flex flex-wrap gap-1.5">
            {chosen.map((a) => (
              <Chip key={a.id} label={a.name || a.id} onRemove={() => onChange({ [field]: chosen.filter((x) => x.id !== a.id) } as Partial<SetForm>)} />
            ))}
          </ul>
        )}
      </Field>
    )
  }
  return (
    <>
      {list("audiences", "Include audiences", "Custom or lookalike audiences to reach.")}
      {list("excluded_audiences", "Leave out audiences", "For example, people who already bought.")}
      {audiences.error && <p className="text-sm text-danger sm:col-span-2">{errorMessage(audiences.error)}</p>}
    </>
  )
}

/** Automatic (Advantage+) placements, or the ones picked by hand that suit the goal. */
export function PlacementsField({ plan, set, at, err, onChange }: { plan: Plan; set: SetForm; at: string; err: ErrorOf; onChange: (patch: Partial<SetForm>) => void }) {
  const t = useT()
  const allowed = placementsFor(plan.objective, plan.special)
  const manual = set.placements.mode === "manual"
  const positions = set.placements.positions.filter((x) => allowed.includes(x))
  const toggle = (p: AdPlacement, on: boolean) => onChange({ placements: { mode: "manual", positions: on ? [...positions, p] : positions.filter((x) => x !== p) } })
  const choices = [
    { value: "automatic" as const, label: "Automatic", description: "Meta shows the ads where they do best (Advantage+ placements). Recommended." },
    { value: "manual" as const, label: "Choose placements", description: "Only the places you pick." },
  ]
  return (
    <Field label="Placements" error={err(`${at}.placements`)} className="sm:col-span-2">
      <div className="grid gap-2 sm:grid-cols-2" role="radiogroup" aria-label={t("Placements")}>
        {choices.map((c) => (
          <button
            key={c.value}
            type="button"
            role="radio"
            aria-checked={set.placements.mode === c.value}
            onClick={() => onChange({ placements: { mode: c.value, positions: c.value === "manual" && !positions.length ? allowed.filter((x) => x !== "whatsapp_status") : positions } })}
            className={cn("rounded-xl border p-3 text-left text-sm transition-colors", set.placements.mode === c.value ? "border-primary bg-primary-soft" : "border-border hover:bg-surface-2")}
          >
            <span className="block font-medium">{t(c.label)}</span>
            <span className="block text-xs text-muted">{t(c.description)}</span>
          </button>
        ))}
      </div>
      {manual && (
        <div className="mt-2 grid gap-2 sm:grid-cols-2">
          {PLACEMENTS.filter((p) => allowed.includes(p.value)).map((p) => (
            <Checkbox key={p.value} label={t(p.label)} checked={positions.includes(p.value)} onCheckedChange={(on) => toggle(p.value, on)} />
          ))}
          {allowed.includes("whatsapp_status") && (
            <p className="text-xs text-muted sm:col-span-2">
              <T>WhatsApp Status runs only together with Instagram Stories.</T>
            </p>
          )}
        </div>
      )}
    </Field>
  )
}
