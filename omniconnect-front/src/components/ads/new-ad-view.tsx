"use client"

import { useEffect, useMemo, useState } from "react"
import Link from "next/link"
import { useRouter, useSearchParams } from "next/navigation"
import { useQuery } from "@tanstack/react-query"
import { Bookmark, ImagePlus, MessageCircle, X } from "lucide-react"
import { toast } from "sonner"
import { adDraftsApi, adsApi, type AdDraft, type AdDraftBody } from "@/api/ads.api"
import { accountsApi } from "@/api/channels.api"
import { uploadsApi } from "@/api/inbox.api"
import { Badge } from "@/components/ui/badge"
import { Button, buttonClass } from "@/components/ui/button"
import { Card, CardBody, CardHeader } from "@/components/ui/card"
import { Field, Input, Select, Textarea } from "@/components/ui/input"
import { Skeleton } from "@/components/ui/skeleton"
import { PageHeader } from "@/components/shared/page-header"
import { EmptyState, ErrorState } from "@/components/shared/states"
import { useCanSpend } from "@/components/ads/ads-shared"
import { useMutate } from "@/hooks/use-mutate"
import { countryOptions } from "@/lib/countries"
import { T, translate, useI18n, useT } from "@/lib/i18n"

const AGES = Array.from({ length: 48 }, (_, i) => 18 + i)
const MAX_IMAGE = 8 * 1024 * 1024

const CATEGORIES = [
  { value: "NONE", label: "None of these" },
  { value: "HOUSING", label: "Housing" },
  { value: "EMPLOYMENT", label: "Jobs" },
  { value: "FINANCIAL_PRODUCTS_SERVICES", label: "Loans, credit, insurance or other financial products" },
  { value: "ISSUES_ELECTIONS_POLITICS", label: "Politics, elections or social issues" },
]

const EMPTY = { account_id: "", page_id: "", name: "", daily_budget: "", ends_at: "", age_min: "18", age_max: "65", gender: "all", special: "", headline: "", text: "" }

/** The form as a saved draft left it. */
const fromDraft = (d: AdDraft): typeof EMPTY => {
  const x = d.data
  return { ...EMPTY, ...Object.fromEntries(Object.entries(x).filter(([k, v]) => k !== "countries" && typeof v === "string")), name: d.name ?? "" }
}

/** One campaign with one ad, created switched off. It can be saved as a draft first: that stays here and is never sent to Meta. */
export function NewAdView() {
  const t = useT()
  const router = useRouter()
  const language = useI18n((s) => s.language)
  const canSpend = useCanSpend()
  const accounts = useQuery({ queryKey: ["ads", "accounts"], queryFn: adsApi.accounts })
  const pages = useQuery({ queryKey: ["connected-accounts", "meta-pages"], queryFn: accountsApi.metaPages, enabled: canSpend })
  const [v, setV] = useState(EMPTY)
  const [countries, setCountries] = useState<string[]>([])
  const [image, setImage] = useState<File | null>(null)
  // ?draft=<id>: go on with a saved draft. Its picture is already uploaded.
  const draftParam = useSearchParams().get("draft") ?? ""
  const [draftId, setDraftId] = useState(draftParam)
  const [saved, setSaved] = useState<AdDraft["media"]>(null)
  const [loaded, setLoaded] = useState("")
  const draft = useQuery({ queryKey: ["ads", "drafts", draftParam], queryFn: () => adDraftsApi.get(draftParam), enabled: !!draftParam && canSpend })
  // Filled once, as soon as the draft has loaded (state adjusted while rendering, not in an effect).
  const d = draft.data
  if (d && loaded !== d.id) {
    setLoaded(d.id)
    setV(fromDraft(d))
    setCountries(d.data.countries ?? [])
    setSaved(d.media)
  }
  const [tried, setTried] = useState(false)
  const set = (patch: Partial<typeof v>) => setV((x) => ({ ...x, ...patch }))
  const options = useMemo(() => countryOptions(language), [language])
  const account = accounts.data?.find((a) => a.id === v.account_id) ?? accounts.data?.[0]
  const page = pages.data?.find((p) => p.id === v.page_id) ?? (pages.data?.length === 1 ? pages.data[0] : undefined)

  const preview = useMemo(() => (image ? URL.createObjectURL(image) : null), [image])
  useEffect(() => () => void (preview && URL.revokeObjectURL(preview)), [preview])

  const bad = {
    page: !page ? "Choose a Page" : undefined,
    name: !v.name.trim() ? "Give it a name" : undefined,
    budget: !(Number(v.daily_budget) >= 0.5) ? "Enter an amount per day" : undefined,
    countries: !countries.length ? "Choose at least one country" : undefined,
    age: Number(v.age_max) < Number(v.age_min) ? "The second age must be higher" : undefined,
    special: !v.special ? "Meta needs an answer to this" : undefined,
    headline: !v.headline.trim() ? "Write a headline" : undefined,
    text: !v.text.trim() ? "Write the text of the ad" : undefined,
    image: !image && !saved ? "Add a picture" : undefined,
  }
  const err = (k: keyof typeof bad) => (tried ? bad[k] : undefined)

  const create = useMutate(
    () => {
      const f = new FormData()
      const body: Record<string, string> = {
        account_id: account!.id, page_id: page!.id, name: v.name.trim(), daily_budget: v.daily_budget, age_min: v.age_min, age_max: v.age_max, gender: v.gender,
        special_ad_category: v.special === "NONE" ? "" : v.special, headline: v.headline.trim(), text: v.text.trim(),
      }
      for (const [k, x] of Object.entries(body)) f.append(k, x)
      if (v.ends_at) f.append("ends_at", new Date(v.ends_at).toISOString())
      countries.forEach((c) => f.append("countries[]", c))
      if (image) f.append("image", image)
      else f.append("media_id", saved!.id)
      if (draftId) f.append("draft_id", draftId)
      return adsApi.create(f)
    },
    { success: "Campaign created. It is switched off until you turn it on.", invalidate: [["ads"]], onSuccess: (d) => router.replace(`/campaigns/ads/details?id=${d.id}`) },
  )

  // Kept here only; a new picture is uploaded first so the draft keeps it.
  const saveDraft = useMutate(
    async () => {
      let media = saved
      if (image) {
        const u = await uploadsApi.upload(image, "ads")
        media = { id: u.id!, url: u.url, file_name: image.name }
      }
      const body: AdDraftBody = {
        name: v.name.trim() || null,
        media_id: media?.id ?? null,
        data: { ...v, account_id: account?.id, page_id: page?.id ?? v.page_id, gender: v.gender as AdDraftBody["data"]["gender"], countries },
      }
      const d = draftId ? await adDraftsApi.update(draftId, body) : await adDraftsApi.create(body)
      setImage(null)
      setSaved(d.media)
      return d
    },
    {
      success: "Draft saved. Nothing was sent to Meta.",
      invalidate: [["ads", "drafts"]],
      onSuccess: (d) => {
        if (!draftId) {
          setDraftId(d.id)
          setLoaded(d.id)
          router.replace(`/campaigns/ads/new?draft=${d.id}`)
        }
      },
    },
  )

  if (!canSpend) return <EmptyState title="Only owners and administrators can make ads" description="Ads cost money, so other roles can only look at them." />
  if (accounts.isLoading || pages.isLoading || draft.isLoading) return <Skeleton className="h-96" />
  if (accounts.error || pages.error || draft.error) return <ErrorState error={accounts.error ?? pages.error ?? draft.error} onRetry={() => void Promise.all([accounts.refetch(), pages.refetch(), draftParam ? draft.refetch() : null])} />
  if (!account)
    return (
      <EmptyState
        title="Add an ad account first"
        action={
          <Link href="/campaigns/ads" className={buttonClass()}>
            <T>Go to Meta ads</T>
          </Link>
        }
      />
    )

  return (
    <>
      <PageHeader
        back="/campaigns/ads"
        title={draftId ? "Ad campaign draft" : "New ad campaign"}
        description="An ad on Facebook and Instagram with a button that opens a WhatsApp chat with you."
        actions={
          <Button variant="outline" loading={saveDraft.isPending} disabled={create.isPending} onClick={() => saveDraft.mutate(undefined)}>
            {!saveDraft.isPending && <Bookmark />} Save as draft
          </Button>
        }
      />
      <form
        className="grid grid-cols-1 gap-6 xl:grid-cols-[minmax(0,1fr)_360px]"
        onSubmit={(e) => {
          e.preventDefault()
          setTried(true)
          if (Object.values(bad).some(Boolean)) toast.error(translate("Some fields still need an answer."))
          else create.mutate(undefined)
        }}
      >
        <div className="min-w-0 space-y-6">
          <Card>
            <CardHeader title="The ad" />
            <CardBody className="grid grid-cols-1 gap-4 sm:grid-cols-2">
              <Field label="Campaign name" htmlFor="ad-name" required error={err("name")} hint="Only you see this.">
                <Input id="ad-name" maxLength={200} value={v.name} onChange={(e) => set({ name: e.target.value })} />
              </Field>
              <Field label="Facebook Page" htmlFor="ad-page" required error={err("page")} hint="Its linked WhatsApp number gets the chats.">
                <Select id="ad-page" value={page?.id ?? ""} onChange={(e) => set({ page_id: e.target.value })}>
                  <option value="">Choose…</option>
                  {(pages.data ?? []).map((p) => (
                    <option key={p.id} value={p.id}>
                      {p.name}
                    </option>
                  ))}
                </Select>
              </Field>
              <Field label="Picture" htmlFor="ad-image" required error={err("image")} hint="JPG or PNG, up to 8 MB. Square works best." className="sm:col-span-2">
                <label className="flex min-h-24 cursor-pointer items-center justify-center gap-2 rounded-xl border border-dashed border-border p-3 text-sm text-muted focus-within:border-primary hover:bg-surface-2">
                  <ImagePlus className="size-5 shrink-0" /> <span className="min-w-0 truncate">{image ? image.name : saved ? (saved.file_name ?? t("The saved picture")) : t("Choose a picture")}</span>
                  <input
                    id="ad-image"
                    type="file"
                    accept="image/jpeg,image/png"
                    className="sr-only"
                    onChange={(e) => {
                      const f = e.target.files?.[0]
                      e.target.value = ""
                      if (f && f.size > MAX_IMAGE) toast.error(translate("This picture is larger than 8 MB."))
                      else if (f) setImage(f)
                    }}
                  />
                </label>
              </Field>
              <Field label="Text" htmlFor="ad-text" required error={err("text")} className="sm:col-span-2">
                <Textarea id="ad-text" maxLength={2000} value={v.text} onChange={(e) => set({ text: e.target.value })} />
              </Field>
              <Field label="Headline" htmlFor="ad-headline" required error={err("headline")} hint="Shown in bold under the picture." className="sm:col-span-2">
                <Input id="ad-headline" maxLength={80} value={v.headline} onChange={(e) => set({ headline: e.target.value })} />
              </Field>
            </CardBody>
          </Card>
          <Card>
            <CardHeader title="Who sees it" />
            <CardBody className="grid grid-cols-1 gap-4 sm:grid-cols-2">
              <Field label="Countries" htmlFor="ad-countries" required error={err("countries")} className="sm:col-span-2">
                <Select id="ad-countries" value="" onChange={(e) => e.target.value && setCountries([...countries, e.target.value])} disabled={countries.length >= 25}>
                  <option value="">Add a country…</option>
                  {options.filter((o) => !countries.includes(o.value)).map((o) => (
                    <option key={o.value} value={o.value}>
                      {o.label}
                    </option>
                  ))}
                </Select>
                {countries.length > 0 && (
                  <ul className="mt-2 flex flex-wrap gap-1.5">
                    {countries.map((c) => {
                      const label = options.find((o) => o.value === c)?.label ?? c
                      return (
                        <li key={c}>
                          <button type="button" onClick={() => setCountries(countries.filter((x) => x !== c))} className="inline-flex items-center gap-1 rounded-full bg-primary-soft px-2.5 py-1 text-xs font-medium text-primary-strong" aria-label={t("Remove {name}", { name: label })}>
                            {label} <X className="size-3" />
                          </button>
                        </li>
                      )
                    })}
                  </ul>
                )}
              </Field>
              <Field label="Age" htmlFor="ad-age" error={err("age")}>
                <div className="flex items-center gap-2">
                  <Select id="ad-age" aria-label="Youngest" value={v.age_min} onChange={(e) => set({ age_min: e.target.value })}>
                    {AGES.map((a) => (
                      <option key={a} value={a}>
                        {a}
                      </option>
                    ))}
                  </Select>
                  <span className="text-sm text-muted">
                    <T>to</T>
                  </span>
                  <Select aria-label="Oldest" value={v.age_max} onChange={(e) => set({ age_max: e.target.value })}>
                    {AGES.map((a) => (
                      <option key={a} value={a}>
                        {a === 65 ? "65+" : a}
                      </option>
                    ))}
                  </Select>
                </div>
              </Field>
              <Field label="Gender" htmlFor="ad-gender">
                <Select id="ad-gender" value={v.gender} onChange={(e) => set({ gender: e.target.value })}>
                  <option value="all">Everyone</option>
                  <option value="women">Women</option>
                  <option value="men">Men</option>
                </Select>
              </Field>
              <Field label="Is this ad about one of these?" htmlFor="ad-special" required error={err("special")} hint="Meta has strict rules for these topics and can close accounts that hide them." className="sm:col-span-2">
                <Select id="ad-special" value={v.special} onChange={(e) => set({ special: e.target.value })}>
                  <option value="">Choose…</option>
                  {CATEGORIES.map((c) => (
                    <option key={c.value} value={c.value}>
                      {c.label}
                    </option>
                  ))}
                </Select>
              </Field>
            </CardBody>
          </Card>
          <Card>
            <CardHeader title="Budget" description="Meta charges your ad account directly. Nothing is spent while the campaign is off." />
            <CardBody className="grid grid-cols-1 gap-4 sm:grid-cols-2">
              {accounts.data!.length > 1 && (
                <Field label="Ad account" htmlFor="ad-account" className="sm:col-span-2">
                  <Select id="ad-account" value={account.id} onChange={(e) => set({ account_id: e.target.value })}>
                    {accounts.data!.map((a) => (
                      <option key={a.id} value={a.id}>
                        {a.name}
                      </option>
                    ))}
                  </Select>
                </Field>
              )}
              <Field label={t("Per day, in {currency}", { currency: account.currency })} htmlFor="ad-budget" required error={err("budget")} hint="Meta may spend a little more on good days and less on others.">
                <Input id="ad-budget" type="number" inputMode="decimal" min={0.5} step="any" value={v.daily_budget} onChange={(e) => set({ daily_budget: e.target.value })} />
              </Field>
              <Field label="Stop on" htmlFor="ad-end" hint="Optional. Without a date it runs until you switch it off.">
                <Input id="ad-end" type="datetime-local" value={v.ends_at} onChange={(e) => set({ ends_at: e.target.value })} />
              </Field>
            </CardBody>
          </Card>
        </div>
        <aside className="space-y-4 xl:sticky xl:top-24 xl:self-start">
          <Card className="overflow-hidden">
            <div className="flex items-center gap-2 p-3 text-sm">
              <span className="flex size-9 items-center justify-center rounded-full bg-surface-2 font-semibold">{(page?.name ?? "P")[0]}</span>
              <span>
                <span className="block font-medium">{page?.name ?? t("Your Page")}</span>
                <span className="block text-xs text-muted">{t("Sponsored")}</span>
              </span>
            </div>
            <p className="whitespace-pre-wrap break-words px-3 pb-3 text-sm">{v.text || <span className="text-muted">{t("The text of your ad")}</span>}</p>
            {preview || saved ? (
              // eslint-disable-next-line @next/next/no-img-element
              <img src={preview ?? saved!.url} alt={t("The picture you chose")} className="aspect-square w-full object-cover" />
            ) : (
              <div className="flex aspect-square w-full items-center justify-center bg-surface-2 text-muted">
                <ImagePlus className="size-8" />
              </div>
            )}
            <div className="flex items-center gap-2 p-3">
              <p className="min-w-0 flex-1 truncate text-sm font-semibold">{v.headline || t("Headline")}</p>
              <span className="inline-flex shrink-0 items-center gap-1 rounded-lg bg-surface-2 px-2.5 py-1.5 text-xs font-medium">
                <MessageCircle className="size-3.5" /> WhatsApp
              </span>
            </div>
          </Card>
          <div className="rounded-xl bg-info-soft p-4 text-sm text-fg">
            <Badge tone="info" className="mb-2">
              <T>Starts switched off</T>
            </Badge>
            <p>
              <T>After you create it, look it over and switch it on yourself. Meta reviews every ad first, usually within a day.</T>
            </p>
          </div>
          <Button type="submit" className="w-full" loading={create.isPending} disabled={saveDraft.isPending}>
            Create campaign
          </Button>
        </aside>
      </form>
    </>
  )
}
