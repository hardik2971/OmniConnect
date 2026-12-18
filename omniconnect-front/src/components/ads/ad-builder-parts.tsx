"use client"

import { useEffect, useMemo, useState } from "react"
import { useQuery } from "@tanstack/react-query"
import { Copy, Film, ImagePlus, LogIn, MessageCircle, Plus, RefreshCw, Trash2, X } from "lucide-react"
import { toast } from "sonner"
import { adBuilderApi, type AdGoal, type LeadFormBody } from "@/api/ads.api"
import { accountsApi, type MetaPage } from "@/api/channels.api"
import { Badge } from "@/components/ui/badge"
import { Button } from "@/components/ui/button"
import { Card, CardBody, CardHeader } from "@/components/ui/card"
import { Dialog } from "@/components/ui/dialog"
import { Field, Input, Select, Textarea } from "@/components/ui/input"
import { Checkbox } from "@/components/ui/switch"
import { useMutate } from "@/hooks/use-mutate"
import { errorMessage } from "@/lib/http"
import { countryOptions } from "@/lib/countries"
import { T, translate, useI18n, useT } from "@/lib/i18n"
import { formatNumber } from "@/lib/utils"
import { CTA_LABELS, dailyFor, GOALS, hasWhere, newAd, targetingOf, utmFor, type AdForm, type Plan, type SetForm } from "@/components/ads/ad-builder-model"
import { CustomAudiencesFields, InterestsField, PlacementsField, PlacesField, SavedAudienceField } from "@/components/ads/ad-targeting"

const AGES = Array.from({ length: 48 }, (_, i) => 18 + i)
const MAX_IMAGE = 8 * 1024 * 1024
const MAX_VIDEO = 100 * 1024 * 1024

export type ErrorOf = (path: string) => string | undefined

/** A local preview of a chosen file, released when it changes. */
function useObjectUrl(file: File | null) {
  const url = useMemo(() => (file ? URL.createObjectURL(file) : null), [file])
  useEffect(() => () => void (url && URL.revokeObjectURL(url)), [url])
  return url
}

function pick(accept: string, onFile: (f: File) => void) {
  return (e: React.ChangeEvent<HTMLInputElement>) => {
    const f = e.target.files?.[0]
    e.target.value = ""
    if (!f) return
    const video = f.type.startsWith("video/")
    if (f.size > (video ? MAX_VIDEO : MAX_IMAGE)) toast.error(translate(video ? "This video is larger than 100 MB." : "This picture is larger than 8 MB."))
    else if (!accept.split(",").some((a) => f.type === a)) toast.error(translate("Choose a JPG or PNG picture, or an MP4 or MOV video."))
    else onFile(f)
  }
}

// ── Ad sets ──────────────────────────────────────────────────────────────────

export function AdSetEditor({
  plan,
  set,
  index,
  currency,
  err,
  onChange,
  onCopy,
  onRemove,
}: {
  plan: Plan
  set: SetForm
  index: number
  currency: string
  err: ErrorOf
  onChange: (patch: Partial<SetForm>) => void
  onCopy: () => void
  onRemove?: () => void
}) {
  const t = useT()
  const language = useI18n((s) => s.language)
  const options = useMemo(() => countryOptions(language), [language])
  const at = `ad_sets.${index}`
  const id = (k: string) => `set-${set.key}-${k}`
  return (
    <Card>
      <CardHeader
        title={set.name || t("Ad set {n}", { n: String(index + 1) })}
        description="Who sees the ads of this set."
        action={
          <div className="flex gap-1">
            <Button type="button" variant="ghost" size="icon-sm" aria-label={t("Copy this ad set")} onClick={onCopy}>
              <Copy />
            </Button>
            {onRemove && (
              <Button type="button" variant="ghost" size="icon-sm" aria-label={t("Remove this ad set")} onClick={onRemove}>
                <Trash2 />
              </Button>
            )}
          </div>
        }
      />
      <CardBody className="grid grid-cols-1 gap-4 sm:grid-cols-2">
        {err(at) && <p className="rounded-xl bg-danger-soft p-3 text-sm text-danger sm:col-span-2">{err(at)}</p>}
        <Field label="Ad set name" htmlFor={id("name")} required error={err(`${at}.name`)} hint="Only you see this.">
          <Input id={id("name")} maxLength={200} value={set.name} onChange={(e) => onChange({ name: e.target.value })} />
        </Field>
        {plan.budget.level === "ad_set" && (
          <Field
            label={t(plan.budget.type === "daily" ? "Per day, in {currency}" : "In total, in {currency}", { currency })}
            htmlFor={id("budget")}
            required
            error={err(`${at}.budget`)}
          >
            <Input id={id("budget")} type="number" inputMode="decimal" min={0.5} step="any" value={set.budget} onChange={(e) => onChange({ budget: e.target.value })} />
          </Field>
        )}
        <SavedAudienceField plan={plan} set={set} at={at} err={err} onChange={onChange} />
        {!set.saved_audience_id && (
          <>
            <Field label="Countries" htmlFor={id("countries")} required={!set.locations.length} error={err(`${at}.countries`)} className="sm:col-span-2">
              <Select id={id("countries")} value="" onChange={(e) => e.target.value && onChange({ countries: [...set.countries, e.target.value] })} disabled={set.countries.length >= 25}>
                <option value="">Add a country…</option>
                {options.filter((o) => !set.countries.includes(o.value)).map((o) => (
                  <option key={o.value} value={o.value}>
                    {o.label}
                  </option>
                ))}
              </Select>
              {set.countries.length > 0 && (
                <ul className="mt-2 flex flex-wrap gap-1.5">
                  {set.countries.map((c) => {
                    const label = options.find((o) => o.value === c)?.label ?? c
                    return (
                      <li key={c}>
                        <button type="button" onClick={() => onChange({ countries: set.countries.filter((x) => x !== c) })} className="inline-flex items-center gap-1 rounded-full bg-primary-soft px-2.5 py-1 text-xs font-medium text-primary-strong" aria-label={t("Remove {name}", { name: label })}>
                          {label} <X className="size-3" />
                        </button>
                      </li>
                    )
                  })}
                </ul>
              )}
            </Field>
            <PlacesField set={set} at={at} err={err} onChange={onChange} />
            <Field label="Age" htmlFor={id("age")} error={err(`${at}.age_max`)}>
              <div className="flex items-center gap-2">
                <Select id={id("age")} aria-label="Youngest" value={set.age_min} onChange={(e) => onChange({ age_min: e.target.value })}>
                  {AGES.map((a) => (
                    <option key={a} value={a}>
                      {a}
                    </option>
                  ))}
                </Select>
                <span className="text-sm text-muted">
                  <T>to</T>
                </span>
                <Select aria-label="Oldest" value={set.age_max} onChange={(e) => onChange({ age_max: e.target.value })}>
                  {AGES.map((a) => (
                    <option key={a} value={a}>
                      {a === 65 ? "65+" : a}
                    </option>
                  ))}
                </Select>
              </div>
            </Field>
            <Field label="Gender" htmlFor={id("gender")}>
              <Select id={id("gender")} value={set.gender} onChange={(e) => onChange({ gender: e.target.value as SetForm["gender"] })}>
                <option value="all">Everyone</option>
                <option value="women">Women</option>
                <option value="men">Men</option>
              </Select>
            </Field>
            <InterestsField set={set} at={at} err={err} onChange={onChange} />
          </>
        )}
        <CustomAudiencesFields plan={plan} set={set} at={at} err={err} onChange={onChange} />
        <PlacementsField plan={plan} set={set} at={at} err={err} onChange={onChange} />
      </CardBody>
    </Card>
  )
}

// ── Ads ──────────────────────────────────────────────────────────────────────

export function AdEditor({
  plan,
  ad,
  path,
  number,
  err,
  onChange,
  onRemove,
}: {
  plan: Plan
  ad: AdForm
  path: string
  number: number
  err: ErrorOf
  onChange: (patch: Partial<AdForm>) => void
  onRemove?: () => void
}) {
  const t = useT()
  const goal = GOALS[plan.objective]
  const id = (k: string) => `ad-${ad.key}-${k}`
  const video = ad.file ? ad.file.type.startsWith("video/") : ad.media?.media_type === "video"
  const chosen = ad.file?.name ?? ad.media?.file_name ?? (ad.media ? t("The saved file") : null)
  return (
    <div className="space-y-4 rounded-xl border border-border p-4">
      <div className="flex items-center gap-2">
        <p className="flex-1 text-sm font-semibold">{ad.name || t("Ad {n}", { n: String(number) })}</p>
        {onRemove && (
          <Button type="button" variant="ghost" size="icon-sm" aria-label={t("Remove this ad")} onClick={onRemove}>
            <Trash2 />
          </Button>
        )}
      </div>
      {err(path) && <p className="rounded-xl bg-danger-soft p-3 text-sm text-danger">{err(path)}</p>}
      <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
        <Field label="Ad name" htmlFor={id("name")} hint="Optional. Only you see this.">
          <Input id={id("name")} maxLength={200} value={ad.name} onChange={(e) => onChange({ name: e.target.value })} />
        </Field>
        {goal.ctas.length > 1 && (
          <Field label="Button" htmlFor={id("cta")}>
            <Select id={id("cta")} value={goal.ctas.includes(ad.cta) ? ad.cta : goal.ctas[0]} onChange={(e) => onChange({ cta: e.target.value })}>
              {goal.ctas.map((c) => (
                <option key={c} value={c}>
                  {CTA_LABELS[c] ?? c}
                </option>
              ))}
            </Select>
          </Field>
        )}
        <Field label="Picture or video" htmlFor={id("media")} required error={err(`${path}.media_id`) ?? err(`${path}.media`)} hint="JPG or PNG up to 8 MB, or MP4 or MOV up to 100 MB." className="sm:col-span-2">
          <label className="flex min-h-20 cursor-pointer items-center justify-center gap-2 rounded-xl border border-dashed border-border p-3 text-sm text-muted focus-within:border-primary hover:bg-surface-2">
            {video ? <Film className="size-5 shrink-0" /> : <ImagePlus className="size-5 shrink-0" />} <span className="min-w-0 truncate">{chosen ?? t("Choose a picture or a video")}</span>
            <input id={id("media")} type="file" accept="image/jpeg,image/png,video/mp4,video/quicktime" className="sr-only" onChange={pick("image/jpeg,image/png,video/mp4,video/quicktime", (f) => onChange({ file: f, media: null }))} />
          </label>
        </Field>
        {video && (
          <Field label="Cover picture" htmlFor={id("cover")} hint="Optional. Without one, Meta's own still from the video is used." className="sm:col-span-2">
            <label className="flex cursor-pointer items-center gap-2 rounded-xl border border-dashed border-border p-3 text-sm text-muted focus-within:border-primary hover:bg-surface-2">
              <ImagePlus className="size-4 shrink-0" /> <span className="min-w-0 truncate">{ad.coverFile?.name ?? ad.cover?.file_name ?? t("Choose a picture")}</span>
              <input id={id("cover")} type="file" accept="image/jpeg,image/png" className="sr-only" onChange={pick("image/jpeg,image/png", (f) => onChange({ coverFile: f, cover: null }))} />
            </label>
          </Field>
        )}
        <Field label="Text" htmlFor={id("text")} required error={err(`${path}.text`)} className="sm:col-span-2">
          <Textarea id={id("text")} maxLength={2000} value={ad.text} onChange={(e) => onChange({ text: e.target.value })} />
        </Field>
        <Field label="Headline" htmlFor={id("headline")} required error={err(`${path}.headline`)}>
          <Input id={id("headline")} maxLength={100} value={ad.headline} onChange={(e) => onChange({ headline: e.target.value })} />
        </Field>
        <Field label="Description" htmlFor={id("description")} hint="Optional. A short line under the headline." error={err(`${path}.description`)}>
          <Input id={id("description")} maxLength={255} value={ad.description} onChange={(e) => onChange({ description: e.target.value })} />
        </Field>
        {goal.link !== "none" && (
          <>
            <Field label="Web address" htmlFor={id("link")} required={goal.link === "required"} error={err(`${path}.link`)} hint={goal.link === "optional" ? "Optional. Without one, the button opens your Page." : undefined}>
              <Input id={id("link")} type="url" inputMode="url" placeholder="https://" maxLength={2000} value={ad.link} onChange={(e) => onChange({ link: e.target.value })} />
            </Field>
            <Field label="Tracking tags" htmlFor={id("utm")} error={err(`${path}.url_tags`)} hint="Added to the web address, so your analytics see where visits came from.">
              <div className="flex gap-2">
                <Input id={id("utm")} maxLength={500} placeholder="utm_source=facebook" value={ad.url_tags} onChange={(e) => onChange({ url_tags: e.target.value })} />
                <Button type="button" variant="outline" onClick={() => onChange({ url_tags: utmFor(plan.name) })}>
                  Suggest
                </Button>
              </div>
            </Field>
          </>
        )}
      </div>
    </div>
  )
}

export function AdSetAds({ plan, set, index, err, onChange }: { plan: Plan; set: SetForm; index: number; err: ErrorOf; onChange: (ads: AdForm[]) => void }) {
  const t = useT()
  return (
    <Card>
      <CardHeader title={set.name || t("Ad set {n}", { n: String(index + 1) })} description={t("{count} ads. Meta shows the ones that work best more often.", { count: String(set.ads.length) })} />
      <CardBody className="space-y-4">
        {set.ads.map((ad, j) => (
          <AdEditor
            key={ad.key}
            plan={plan}
            ad={ad}
            number={j + 1}
            path={`ad_sets.${index}.ads.${j}`}
            err={err}
            onChange={(patch) => onChange(set.ads.map((x) => (x.key === ad.key ? { ...x, ...patch } : x)))}
            onRemove={set.ads.length > 1 ? () => onChange(set.ads.filter((x) => x.key !== ad.key)) : undefined}
          />
        ))}
        {set.ads.length < 10 && (
          <Button type="button" variant="outline" onClick={() => onChange([...set.ads, { ...newAd(), text: set.ads[0]?.text ?? "", headline: set.ads[0]?.headline ?? "", link: set.ads[0]?.link ?? "", url_tags: set.ads[0]?.url_tags ?? "" }])}>
            <Plus /> Add an ad
          </Button>
        )}
      </CardBody>
    </Card>
  )
}

// ── Lead forms ───────────────────────────────────────────────────────────────

const QUESTIONS = [
  { value: "FULL_NAME", label: "Full name" },
  { value: "EMAIL", label: "Email" },
  { value: "PHONE", label: "Phone number" },
  { value: "CITY", label: "City" },
  { value: "ZIP", label: "Postcode" },
  { value: "COMPANY_NAME", label: "Company" },
  { value: "JOB_TITLE", label: "Job title" },
]

export function LeadFormPicker({ pageId, value, error, onChange }: { pageId: string; value: string; error?: string; onChange: (id: string) => void }) {
  const t = useT()
  const forms = useQuery({ queryKey: ["ads", "lead-forms", pageId], queryFn: () => adBuilderApi.leadForms(pageId), enabled: !!pageId })
  const [open, setOpen] = useState(false)
  const [f, setF] = useState<Omit<LeadFormBody, "page_id">>({ name: "", questions: ["FULL_NAME", "EMAIL", "PHONE"], privacy_url: "", privacy_text: "", website_url: "" })
  const create = useMutate((body: LeadFormBody) => adBuilderApi.createLeadForm(body), {
    success: "Form created",
    invalidate: [["ads", "lead-forms", pageId]],
    onSuccess: (form) => {
      onChange(form.id)
      setOpen(false)
    },
  })
  const sync = useMutate((id: string) => adBuilderApi.syncLeadForm(id), { success: (d) => t("{count} new leads", { count: String(d.new) }), invalidate: [["leads"]] })
  const chosen = forms.data?.find((x) => x.id === value)
  return (
    <Field label="Instant form" htmlFor="ad-form" required error={error ?? (forms.error ? errorMessage(forms.error) : undefined)} hint="Leads people leave in it come into Contacts, Ad leads." className="sm:col-span-2">
      <div className="flex flex-wrap gap-2">
        <div className="min-w-48 flex-1">
          <Select id="ad-form" value={value} onChange={(e) => onChange(e.target.value)} disabled={!pageId || forms.isLoading}>
            <option value="">{pageId ? (forms.isLoading ? "Loading…" : "Choose…") : "Choose a Page first"}</option>
            {(forms.data ?? [])
              .filter((x) => x.status === "active" || x.id === value)
              .map((x) => (
                <option key={x.id} value={x.id}>
                  {x.leads_count === null ? x.name : `${x.name} (${x.leads_count})`}
                </option>
              ))}
          </Select>
        </div>
        <Button type="button" variant="outline" disabled={!pageId} onClick={() => setOpen(true)}>
          <Plus /> New form
        </Button>
        {chosen?.tracked && (
          <Button type="button" variant="ghost" loading={sync.isPending} onClick={() => sync.mutate(chosen.id)}>
            {!sync.isPending && <RefreshCw />} Get leads now
          </Button>
        )}
      </div>
      {chosen && chosen.tracked && !chosen.webhook && (
        <p className="mt-1 text-xs text-muted">
          <T>New leads are checked every 30 minutes. Allow lead access when you sign in to Facebook to get them at once.</T>
        </p>
      )}
      <Dialog
        open={open}
        onClose={() => setOpen(false)}
        title="New instant form"
        description="Made on your Facebook Page. People see your questions with their details already filled in."
        footer={
          <>
            <Button variant="ghost" onClick={() => setOpen(false)}>
              Cancel
            </Button>
            <Button loading={create.isPending} disabled={!f.name.trim() || !f.questions.length || !/^https?:\/\/\S+\.\S+/.test(f.privacy_url)} onClick={() => create.mutate({ ...f, page_id: pageId, privacy_text: f.privacy_text || undefined, website_url: f.website_url || undefined })}>
              Create form
            </Button>
          </>
        }
      >
        <div className="space-y-4">
          <Field label="Form name" htmlFor="lf-name" required hint="Only you see this.">
            <Input id="lf-name" maxLength={200} value={f.name} onChange={(e) => setF({ ...f, name: e.target.value })} />
          </Field>
          <fieldset className="space-y-2">
            <legend className="mb-1 text-sm font-medium">
              <T>Questions</T>
            </legend>
            {QUESTIONS.map((q) => (
              <label key={q.value} className="flex items-center gap-2 text-sm">
                <Checkbox
                  checked={f.questions.includes(q.value)}
                  onCheckedChange={(on) => setF({ ...f, questions: on ? [...f.questions, q.value] : f.questions.filter((x) => x !== q.value) })}
                />
                {t(q.label)}
              </label>
            ))}
          </fieldset>
          <Field label="Privacy policy link" htmlFor="lf-privacy" required hint="Meta shows it on every form.">
            <Input id="lf-privacy" type="url" placeholder="https://" value={f.privacy_url} onChange={(e) => setF({ ...f, privacy_url: e.target.value })} />
          </Field>
          <Field label="Link text" htmlFor="lf-privacy-text" hint="Optional.">
            <Input id="lf-privacy-text" maxLength={70} value={f.privacy_text} onChange={(e) => setF({ ...f, privacy_text: e.target.value })} />
          </Field>
          <Field label="Website after sending" htmlFor="lf-site" hint="Optional. A button on the thank-you screen.">
            <Input id="lf-site" type="url" placeholder="https://" value={f.website_url} onChange={(e) => setF({ ...f, website_url: e.target.value })} />
          </Field>
        </div>
      </Dialog>
    </Field>
  )
}

// ── Facebook permissions ─────────────────────────────────────────────────────

/** Shown when the Facebook sign-in has not allowed what this goal needs. */
export function PermissionNotice({ goal }: { goal: AdGoal }) {
  const t = useT()
  const perms = useQuery({ queryKey: ["ads", "permissions"], queryFn: adBuilderApi.permissions, staleTime: 60_000 })
  const signIn = useMutate(() => accountsApi.start("meta"), { onSuccess: (d) => window.location.assign(d.url) })
  const missing = perms.data?.goals[goal]?.missing
  if (!missing?.length) return null
  return (
    <div className="flex flex-col gap-3 rounded-xl bg-warning-soft p-4 text-sm sm:flex-row sm:items-center">
      <p className="min-w-0 flex-1">{t("Sign in to Facebook again and allow: {list}. Without it Meta refuses this kind of campaign.", { list: missing.join(", ") })}</p>
      <Button type="button" variant="outline" loading={signIn.isPending} onClick={() => signIn.mutate(undefined)}>
        {!signIn.isPending && <LogIn />} Sign in again
      </Button>
    </div>
  )
}

// ── Preview and estimate ─────────────────────────────────────────────────────

export function AdPreview({ plan, ad, page }: { plan: Plan; ad: AdForm | undefined; page: MetaPage | undefined }) {
  const t = useT()
  const local = useObjectUrl(ad?.file ?? null)
  const video = ad?.file ? ad.file.type.startsWith("video/") : ad?.media?.media_type === "video"
  const src = local ?? ad?.media?.url ?? null
  const goal = GOALS[plan.objective]
  const cta = ad && goal.ctas.includes(ad.cta) ? ad.cta : goal.ctas[0]
  return (
    <Card className="overflow-hidden">
      <div className="flex items-center gap-2 p-3 text-sm">
        <span className="flex size-9 items-center justify-center rounded-full bg-surface-2 font-semibold">{(page?.name ?? "P")[0]}</span>
        <span>
          <span className="block font-medium">{page?.name ?? t("Your Page")}</span>
          <span className="block text-xs text-muted">{t("Sponsored")}</span>
        </span>
      </div>
      <p className="whitespace-pre-wrap break-words px-3 pb-3 text-sm">{ad?.text || <span className="text-muted">{t("The text of your ad")}</span>}</p>
      {src && video ? (
        <video src={src} controls muted className="aspect-square w-full bg-surface-2 object-cover" />
      ) : src ? (
        // eslint-disable-next-line @next/next/no-img-element
        <img src={src} alt={t("The picture you chose")} className="aspect-square w-full object-cover" />
      ) : (
        <div className="flex aspect-square w-full items-center justify-center bg-surface-2 text-muted">
          <ImagePlus className="size-8" />
        </div>
      )}
      <div className="flex items-center gap-2 p-3">
        <span className="min-w-0 flex-1">
          <span className="block truncate text-sm font-semibold">{ad?.headline || t("Headline")}</span>
          {ad?.description && <span className="block truncate text-xs text-muted">{ad.description}</span>}
        </span>
        <span className="inline-flex shrink-0 items-center gap-1 rounded-lg bg-surface-2 px-2.5 py-1.5 text-xs font-medium">
          {goal.link === "none" && plan.objective !== "leads" && <MessageCircle className="size-3.5" />} {t(CTA_LABELS[cta] ?? cta)}
        </span>
      </div>
    </Card>
  )
}

/** Meta's estimate for one ad set, asked for on demand (each ask is a request to Meta). */
export function EstimateCard({ plan, set, index }: { plan: Plan; set: SetForm; index: number }) {
  const t = useT()
  const ask = useMutate(
    () =>
      adBuilderApi.estimate({
        account_id: plan.account_id,
        objective: plan.objective,
        page_id: plan.page_id || undefined,
        pixel_id: plan.pixel_id || undefined,
        conversion_event: plan.objective === "sales" ? plan.conversion_event : undefined,
        special_ad_category: plan.special && plan.special !== "NONE" ? plan.special : null,
        countries: set.countries,
        ...targetingOf(set),
        age_min: Number(set.age_min),
        age_max: Number(set.age_max),
        gender: set.gender,
        daily_budget: dailyFor(plan, set),
      }),
    { silent: true },
  )
  const e = ask.data
  const range = e?.audience ? `${formatNumber(e.audience.lower)} – ${formatNumber(e.audience.upper)}` : "—"
  return (
    <Card>
      <CardHeader
        title="Estimated daily results"
        description={set.name || t("Ad set {n}", { n: String(index + 1) })}
        action={
          <Button type="button" size="sm" variant="outline" loading={ask.isPending} disabled={!hasWhere(set) || !plan.account_id} onClick={() => ask.mutate(undefined)}>
            {ask.data ? "Check again" : "Estimate"}
          </Button>
        }
      />
      <CardBody className="text-sm">
        {!hasWhere(set) ? (
          <p className="text-muted">
            <T>Choose a country, a place or a saved audience first.</T>
          </p>
        ) : ask.error ? (
          <p className="text-danger">{errorMessage(ask.error)}</p>
        ) : !e ? (
          <p className="text-muted">
            <T>Ask Meta how many people this ad set can reach.</T>
          </p>
        ) : !e.available ? (
          <p className="text-muted">{t("Not available for this audience and goal.")}</p>
        ) : (
          <dl className="grid grid-cols-2 gap-3">
            <div className="col-span-2">
              <dt className="text-xs text-muted">{t("Audience size")}</dt>
              <dd className="font-display text-lg tabular-nums">{range}</dd>
            </div>
            <div>
              <dt className="text-xs text-muted">{t("People reached a day")}</dt>
              <dd className="font-medium tabular-nums">{e.daily ? formatNumber(e.daily.reach) : t("Not available")}</dd>
            </div>
            <div>
              <dt className="text-xs text-muted">{t("Results a day")}</dt>
              <dd className="font-medium tabular-nums">{e.daily ? formatNumber(e.daily.results) : t("Not available")}</dd>
            </div>
          </dl>
        )}
        <Badge tone="neutral" className="mt-3">
          {t("An estimate from Meta, not a promise")}
        </Badge>
      </CardBody>
    </Card>
  )
}
