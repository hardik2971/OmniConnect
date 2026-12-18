"use client"

import { useState } from "react"
import Link from "next/link"
import { useRouter, useSearchParams } from "next/navigation"
import { useQuery } from "@tanstack/react-query"
import { ArrowLeft, ArrowRight, Bookmark, Camera, Check, Globe, Megaphone, MessageCircle, MessagesSquare, Plus, ShoppingBag, UserPlus } from "lucide-react"
import { toast } from "sonner"
import { adBuilderApi, adDraftsApi, adsApi, type AdDraft, type AdGoal } from "@/api/ads.api"
import { accountsApi } from "@/api/channels.api"
import { Badge } from "@/components/ui/badge"
import { Button, buttonClass } from "@/components/ui/button"
import { Card, CardBody, CardHeader } from "@/components/ui/card"
import { Field, Input, Select } from "@/components/ui/input"
import { Skeleton } from "@/components/ui/skeleton"
import { Tabs } from "@/components/ui/tabs"
import { PageHeader } from "@/components/shared/page-header"
import { EmptyState, ErrorState } from "@/components/shared/states"
import { useCanSpend } from "@/components/ads/ads-shared"
import { AdPreview, AdSetAds, AdSetEditor, EstimateCard, LeadFormPicker, PermissionNotice } from "@/components/ads/ad-builder-parts"
import {
  CONVERSION_EVENTS,
  CTA_LABELS,
  GOALS,
  STEPS,
  copySet,
  emptyPlan,
  fromDraft,
  newSet,
  problems,
  stepOf,
  toBody,
  toDraft,
  withUploads,
  type Plan,
  type SetForm,
  type Step,
} from "@/components/ads/ad-builder-model"
import { useMutate } from "@/hooks/use-mutate"
import { ApiError } from "@/lib/http"
import { T, translate, useT } from "@/lib/i18n"
import { cn, formatCurrency } from "@/lib/utils"

const CATEGORIES = [
  { value: "NONE", label: "None of these" },
  { value: "HOUSING", label: "Housing" },
  { value: "EMPLOYMENT", label: "Jobs" },
  { value: "FINANCIAL_PRODUCTS_SERVICES", label: "Loans, credit, insurance or other financial products" },
  { value: "ISSUES_ELECTIONS_POLITICS", label: "Politics, elections or social issues" },
]

const GOAL_ICONS: Record<AdGoal, typeof Globe> = {
  whatsapp: MessageCircle,
  messenger: MessagesSquare,
  instagram: Camera,
  traffic: Globe,
  leads: UserPlus,
  sales: ShoppingBag,
  awareness: Megaphone,
}

const ORDER: Step[] = STEPS.map((s) => s.value)

/**
 * A whole Meta campaign in one wizard: the goal, the budget, one or more ad sets and their ads, then a review. Everything
 * is created switched off. It can be saved as a draft at any step: that stays here and is never sent to Meta.
 */
export function NewAdView() {
  const t = useT()
  const router = useRouter()
  const canSpend = useCanSpend()
  const accounts = useQuery({ queryKey: ["ads", "accounts"], queryFn: adsApi.accounts })
  const pages = useQuery({ queryKey: ["connected-accounts", "meta-pages"], queryFn: accountsApi.metaPages, enabled: canSpend })
  const [plan, setPlanState] = useState<Plan>(emptyPlan)
  const [step, setStep] = useState<Step>("goal")
  const [tried, setTried] = useState<Step[]>([])
  const [server, setServer] = useState<Record<string, string>>({})
  // ?draft=<id>: go on with a saved draft. Its files are already uploaded.
  const draftParam = useSearchParams().get("draft") ?? ""
  const [draftId, setDraftId] = useState(draftParam)
  const [loaded, setLoaded] = useState("")
  const draft = useQuery({ queryKey: ["ads", "drafts", draftParam], queryFn: () => adDraftsApi.get(draftParam), enabled: !!draftParam && canSpend })
  // Filled once, as soon as the draft has loaded (state adjusted while rendering, not in an effect).
  const d = draft.data
  if (d && loaded !== d.id) {
    setLoaded(d.id)
    setPlanState(fromDraft(d))
  }

  const account = accounts.data?.find((a) => a.id === plan.account_id) ?? accounts.data?.find((a) => a.is_default) ?? accounts.data?.[0]
  const page = pages.data?.find((p) => p.id === plan.page_id) ?? (pages.data?.length === 1 ? pages.data[0] : undefined)
  const full: Plan = { ...plan, account_id: account?.id ?? "", page_id: page?.id ?? "" }
  const pixels = useQuery({ queryKey: ["ads", "pixels", account?.id], queryFn: () => adBuilderApi.pixels(account!.id), enabled: canSpend && !!account && plan.objective === "sales" })
  const [previewKey, setPreviewKey] = useState("")

  const setPlan = (patch: Partial<Plan>) => {
    setPlanState((x) => ({ ...x, ...patch }))
    setServer({})
  }
  const setBudget = (patch: Partial<Plan["budget"]>) => setPlan({ budget: { ...plan.budget, ...patch } })
  const setSet = (key: string, patch: Partial<SetForm>) => setPlan({ sets: plan.sets.map((s) => (s.key === key ? { ...s, ...patch } : s)) })

  const local = problems(full, !!page)
  const err = (path: string) => server[path] ?? (tried.includes(stepOf(path)) ? local[path] : undefined)
  const stepHas = (s: Step) => Object.keys(local).some((k) => stepOf(k) === s)

  const go = (to: Step) => {
    // Moving on checks the steps left behind.
    const behind = ORDER.slice(0, ORDER.indexOf(to))
    const bad = behind.find(stepHas)
    if (bad && ORDER.indexOf(to) > ORDER.indexOf(step)) {
      setTried((x) => [...new Set([...x, ...behind])])
      setStep(bad)
      toast.error(translate("Some fields still need an answer."))
      return
    }
    setStep(to)
  }

  const create = useMutate(
    async () => {
      const ready = await withUploads(full)
      setPlanState(ready)
      try {
        return await adBuilderApi.create(toBody(ready, draftId))
      } catch (e) {
        if (e instanceof ApiError && e.errors) {
          const found = Object.fromEntries(Object.entries(e.errors).map(([k, v]) => [k, v[0]]))
          setServer(found)
          const first = Object.keys(found)[0]
          if (first) setStep(stepOf(first))
        }
        throw e
      }
    },
    { success: "Campaign created. It is switched off until you turn it on.", invalidate: [["ads"]], onSuccess: (r) => router.replace(`/campaigns/ads/details?id=${r.id}`) },
  )

  // Kept here only; new files are uploaded first so the draft keeps them.
  const saveDraft = useMutate(
    async () => {
      const ready = await withUploads(full)
      setPlanState(ready)
      const first = ready.sets[0]?.ads[0]?.media
      const body = { name: ready.name.trim() || null, media_id: first?.id ?? null, data: toDraft(ready) }
      return draftId ? await adDraftsApi.update(draftId, body) : await adDraftsApi.create(body)
    },
    {
      success: "Draft saved. Nothing was sent to Meta.",
      invalidate: [["ads", "drafts"]],
      onSuccess: (saved: AdDraft) => {
        if (!draftId) {
          setDraftId(saved.id)
          setLoaded(saved.id)
          router.replace(`/campaigns/ads/new?draft=${saved.id}`)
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

  const goal = GOALS[plan.objective]
  const currency = account.currency
  const money = (v: string | number) => formatCurrency(Number(v) || 0, currency)
  const allAds = plan.sets.flatMap((s) => s.ads)
  const previewAd = allAds.find((a) => a.key === previewKey) ?? allAds[0]
  const index = ORDER.indexOf(step)
  const busy = create.isPending || saveDraft.isPending

  return (
    <>
      <PageHeader
        back="/campaigns/ads"
        title={draftId ? "Ad campaign draft" : "New ad campaign"}
        description="A campaign on Facebook and Instagram. Everything starts switched off."
        actions={
          <Button variant="outline" loading={saveDraft.isPending} disabled={create.isPending} onClick={() => saveDraft.mutate(undefined)}>
            {!saveDraft.isPending && <Bookmark />} Save as draft
          </Button>
        }
      />
      <Tabs items={STEPS.map((s) => ({ value: s.value, label: s.label }))} value={step} onChange={go} className="mb-6" />
      <div className="grid grid-cols-1 gap-6 xl:grid-cols-[minmax(0,1fr)_360px]">
        <div className="min-w-0 space-y-6">
          {step === "goal" && (
            <>
              <Card>
                <CardHeader title="Campaign" />
                <CardBody className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                  <Field label="Campaign name" htmlFor="ad-name" required error={err("name")} hint="Only you see this.">
                    <Input id="ad-name" maxLength={200} value={plan.name} onChange={(e) => setPlan({ name: e.target.value })} />
                  </Field>
                  <Field label="Facebook Page" htmlFor="ad-page" required error={err("page_id")} hint="The ads run in its name.">
                    <Select id="ad-page" value={page?.id ?? ""} onChange={(e) => setPlan({ page_id: e.target.value, lead_form_id: "" })}>
                      <option value="">Choose…</option>
                      {(pages.data ?? []).map((p) => (
                        <option key={p.id} value={p.id}>
                          {p.name}
                        </option>
                      ))}
                    </Select>
                  </Field>
                  {accounts.data!.length > 1 && (
                    <Field label="Ad account" htmlFor="ad-account" className="sm:col-span-2">
                      <Select id="ad-account" value={account.id} onChange={(e) => setPlan({ account_id: e.target.value, pixel_id: "" })}>
                        {accounts.data!.map((a) => (
                          <option key={a.id} value={a.id}>
                            {a.name}
                          </option>
                        ))}
                      </Select>
                    </Field>
                  )}
                </CardBody>
              </Card>
              <Card>
                <CardHeader title="Goal" description="What Meta should get you. It decides who sees the ads and what the button does." />
                <CardBody className="space-y-4">
                  <div role="radiogroup" aria-label={t("Goal")} className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                    {(Object.keys(GOALS) as AdGoal[]).map((g) => {
                      const Icon = GOAL_ICONS[g]
                      const on = plan.objective === g
                      return (
                        <button
                          key={g}
                          type="button"
                          role="radio"
                          aria-checked={on}
                          onClick={() => setPlan({ objective: g })}
                          className={cn("flex gap-3 rounded-xl border p-3 text-left transition-colors", on ? "border-primary bg-primary-soft" : "border-border hover:bg-surface-2")}
                        >
                          <Icon className={cn("mt-0.5 size-5 shrink-0", on ? "text-primary-strong" : "text-muted")} />
                          <span className="min-w-0 flex-1">
                            <span className="block text-sm font-medium">{t(GOALS[g].label)}</span>
                            <span className="block text-xs text-muted">{t(GOALS[g].description)}</span>
                          </span>
                          {on && <Check className="size-4 shrink-0 text-primary-strong" />}
                        </button>
                      )
                    })}
                  </div>
                  <PermissionNotice goal={plan.objective} />
                  {plan.objective === "instagram" && page && !page.instagram && (
                    <p className="rounded-xl bg-warning-soft p-3 text-sm">
                      <T>This Page has no Instagram professional account linked to it. Link one in Meta Business Suite first.</T>
                    </p>
                  )}
                  <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    {plan.objective === "sales" && (
                      <>
                        <Field label="Pixel" htmlFor="ad-pixel" required error={err("pixel_id")} hint={pixels.data && !pixels.data.length ? "This ad account has no pixel. Make one in Meta Events Manager." : "It tells Meta who bought."}>
                          <Select id="ad-pixel" value={plan.pixel_id} onChange={(e) => setPlan({ pixel_id: e.target.value })} disabled={pixels.isLoading}>
                            <option value="">{pixels.isLoading ? "Loading…" : "Choose…"}</option>
                            {(pixels.data ?? []).map((p) => (
                              <option key={p.id} value={p.id}>
                                {p.name}
                              </option>
                            ))}
                          </Select>
                        </Field>
                        <Field label="Count as a result" htmlFor="ad-event">
                          <Select id="ad-event" value={plan.conversion_event} onChange={(e) => setPlan({ conversion_event: e.target.value })}>
                            {CONVERSION_EVENTS.map((c) => (
                              <option key={c.value} value={c.value}>
                                {c.label}
                              </option>
                            ))}
                          </Select>
                        </Field>
                      </>
                    )}
                    {plan.objective === "leads" && <LeadFormPicker pageId={page?.id ?? ""} value={plan.lead_form_id} error={err("lead_form_id")} onChange={(id) => setPlan({ lead_form_id: id })} />}
                    <Field label="Is this campaign about one of these?" htmlFor="ad-special" required error={err("special_ad_category")} hint="Meta has strict rules for these topics and can close accounts that hide them." className="sm:col-span-2">
                      <Select id="ad-special" value={plan.special} onChange={(e) => setPlan({ special: e.target.value })}>
                        <option value="">Choose…</option>
                        {CATEGORIES.map((c) => (
                          <option key={c.value} value={c.value}>
                            {c.label}
                          </option>
                        ))}
                      </Select>
                    </Field>
                  </div>
                </CardBody>
              </Card>
            </>
          )}

          {step === "budget" && (
            <Card>
              <CardHeader title="Budget" description="Meta charges your ad account directly. Nothing is spent while the campaign is off." />
              <CardBody className="space-y-4">
                <div role="radiogroup" aria-label={t("Where the budget is set")} className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                  {(
                    [
                      ["campaign", "One budget for the campaign", "Meta moves money to the ad sets that do best."],
                      ["ad_set", "A budget for each ad set", "Each ad set spends what you give it."],
                    ] as const
                  ).map(([level, label, text]) => (
                    <button
                      key={level}
                      type="button"
                      role="radio"
                      aria-checked={plan.budget.level === level}
                      onClick={() => setBudget({ level })}
                      className={cn("rounded-xl border p-3 text-left transition-colors", plan.budget.level === level ? "border-primary bg-primary-soft" : "border-border hover:bg-surface-2")}
                    >
                      <span className="block text-sm font-medium">{t(label)}</span>
                      <span className="block text-xs text-muted">{t(text)}</span>
                    </button>
                  ))}
                </div>
                <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                  <Field label="Spend" htmlFor="ad-budget-type">
                    <Select id="ad-budget-type" value={plan.budget.type} onChange={(e) => setBudget({ type: e.target.value as Plan["budget"]["type"] })}>
                      <option value="daily">Per day</option>
                      <option value="lifetime">In total, until the end date</option>
                    </Select>
                  </Field>
                  {plan.budget.level === "campaign" ? (
                    <Field label={t(plan.budget.type === "daily" ? "Per day, in {currency}" : "In total, in {currency}", { currency })} htmlFor="ad-amount" required error={err("budget.amount")}>
                      <Input id="ad-amount" type="number" inputMode="decimal" min={0.5} step="any" value={plan.budget.amount} onChange={(e) => setBudget({ amount: e.target.value })} />
                    </Field>
                  ) : (
                    <p className="self-end pb-2 text-sm text-muted">
                      <T>You set the amount on each ad set in the next step.</T>
                    </p>
                  )}
                  <Field label="Bidding" htmlFor="ad-bid" hint={plan.budget.bid_strategy === "cost_cap" ? "Meta keeps the average cost per result near this, and may spend less." : "Meta gets the most results for the budget."}>
                    <Select id="ad-bid" value={plan.budget.bid_strategy} onChange={(e) => setBudget({ bid_strategy: e.target.value as Plan["budget"]["bid_strategy"] })}>
                      <option value="lowest_cost">Lowest cost</option>
                      <option value="cost_cap">Cost cap</option>
                    </Select>
                  </Field>
                  {plan.budget.bid_strategy === "cost_cap" && (
                    <Field label={t("Cost per result, in {currency}", { currency })} htmlFor="ad-bid-amount" required error={err("budget.bid_amount")}>
                      <Input id="ad-bid-amount" type="number" inputMode="decimal" min={0.01} step="any" value={plan.budget.bid_amount} onChange={(e) => setBudget({ bid_amount: e.target.value })} />
                    </Field>
                  )}
                  <Field label="Start on" htmlFor="ad-start" hint="Optional. Without a date it starts when you switch it on." error={err("starts_at")}>
                    <Input id="ad-start" type="datetime-local" value={plan.starts_at} onChange={(e) => setPlan({ starts_at: e.target.value })} />
                  </Field>
                  <Field label="Stop on" htmlFor="ad-end" required={plan.budget.type === "lifetime"} error={err("ends_at")} hint={plan.budget.type === "lifetime" ? undefined : "Optional. Without a date it runs until you switch it off."}>
                    <Input id="ad-end" type="datetime-local" value={plan.ends_at} onChange={(e) => setPlan({ ends_at: e.target.value })} />
                  </Field>
                </div>
              </CardBody>
            </Card>
          )}

          {step === "audience" && (
            <>
              {plan.sets.map((s, i) => (
                <AdSetEditor
                  key={s.key}
                  plan={full}
                  set={s}
                  index={i}
                  currency={currency}
                  err={err}
                  onChange={(patch) => setSet(s.key, patch)}
                  onCopy={() => plan.sets.length < 10 && setPlan({ sets: [...plan.sets.slice(0, i + 1), copySet(s), ...plan.sets.slice(i + 1)] })}
                  onRemove={plan.sets.length > 1 ? () => setPlan({ sets: plan.sets.filter((x) => x.key !== s.key) }) : undefined}
                />
              ))}
              {plan.sets.length < 10 && (
                <Button type="button" variant="outline" onClick={() => setPlan({ sets: [...plan.sets, newSet(plan.sets.length + 1)] })}>
                  <Plus /> Add an ad set
                </Button>
              )}
            </>
          )}

          {step === "ads" &&
            plan.sets.map((s, i) => (
              <AdSetAds
                key={s.key}
                plan={plan}
                set={s}
                index={i}
                err={err}
                onChange={(ads) => {
                  const changed = ads.find((a, j) => a !== s.ads[j])
                  if (changed) setPreviewKey(changed.key)
                  setSet(s.key, { ads })
                }}
              />
            ))}

          {step === "review" && (
            <Card>
              <CardHeader title="Look it over" description="This is what is made in your ad account, switched off." />
              <CardBody className="space-y-5 text-sm">
                {server.campaign && <p className="rounded-xl bg-danger-soft p-3 text-danger">{server.campaign}</p>}
                <dl className="grid grid-cols-1 gap-x-6 gap-y-3 sm:grid-cols-2">
                  {(
                    [
                      ["Campaign", plan.name || "—"],
                      ["Goal", t(goal.label)],
                      ["Facebook Page", page?.name ?? "—"],
                      ["Ad account", account.name],
                      [
                        "Budget",
                        plan.budget.level === "campaign"
                          ? t(plan.budget.type === "daily" ? "{amount} a day for the campaign" : "{amount} in total for the campaign", { amount: money(plan.budget.amount) })
                          : t(plan.budget.type === "daily" ? "{amount} a day across the ad sets" : "{amount} in total across the ad sets", { amount: money(plan.sets.reduce((n, s) => n + (Number(s.budget) || 0), 0)) }),
                      ],
                      ["Bidding", plan.budget.bid_strategy === "cost_cap" ? t("Cost cap of {amount}", { amount: money(plan.budget.bid_amount) }) : t("Lowest cost")],
                      ["Runs", [plan.starts_at ? t("from {date}", { date: new Date(plan.starts_at).toLocaleString() }) : t("from when you switch it on"), plan.ends_at ? t("until {date}", { date: new Date(plan.ends_at).toLocaleString() }) : t("until you switch it off")].join(" ")],
                    ] as const
                  ).map(([label, value]) => (
                    <div key={label}>
                      <dt className="text-xs text-muted">{t(label)}</dt>
                      <dd className="font-medium">{value}</dd>
                    </div>
                  ))}
                </dl>
                <ul className="space-y-3">
                  {plan.sets.map((s, i) => (
                    <li key={s.key} className="rounded-xl border border-border p-3">
                      <p className="font-medium">
                        {s.name || t("Ad set {n}", { n: String(i + 1) })}
                        {err(`ad_sets.${i}`) && <span className="ml-2 text-danger">{err(`ad_sets.${i}`)}</span>}
                      </p>
                      <p className="text-xs text-muted">
                        {[s.countries.join(", ") || "—", `${s.age_min}–${s.age_max === "65" ? "65+" : s.age_max}`, plan.budget.level === "ad_set" ? money(s.budget) : null].filter(Boolean).join(" · ")}
                      </p>
                      <ul className="mt-2 space-y-1">
                        {s.ads.map((a, j) => (
                          <li key={a.key} className="flex flex-wrap items-center gap-2">
                            <Badge tone={a.media?.media_type === "video" || a.file?.type.startsWith("video/") ? "accent" : "neutral"}>{t(a.media?.media_type === "video" || a.file?.type.startsWith("video/") ? "Video" : "Picture")}</Badge>
                            <span className="min-w-0 truncate">{a.name || a.headline || t("Ad {n}", { n: String(j + 1) })}</span>
                            <span className="text-xs text-muted">{t(CTA_LABELS[goal.ctas.includes(a.cta) ? a.cta : goal.ctas[0]] ?? "")}</span>
                            {(err(`ad_sets.${i}.ads.${j}`) || err(`ad_sets.${i}.ads.${j}.media`)) && <span className="w-full text-xs text-danger">{err(`ad_sets.${i}.ads.${j}`) ?? err(`ad_sets.${i}.ads.${j}.media`)}</span>}
                          </li>
                        ))}
                      </ul>
                    </li>
                  ))}
                </ul>
              </CardBody>
            </Card>
          )}

          <div className="flex justify-between gap-2">
            <Button type="button" variant="ghost" disabled={index === 0 || busy} onClick={() => setStep(ORDER[index - 1])}>
              <ArrowLeft /> Back
            </Button>
            {step === "review" ? (
              <Button
                type="button"
                loading={create.isPending}
                disabled={saveDraft.isPending}
                onClick={() => {
                  const bad = ORDER.find(stepHas)
                  if (bad) {
                    setTried(ORDER)
                    setStep(bad)
                    toast.error(translate("Some fields still need an answer."))
                  } else create.mutate(undefined)
                }}
              >
                Create campaign
              </Button>
            ) : (
              <Button type="button" onClick={() => go(ORDER[index + 1])}>
                Next <ArrowRight />
              </Button>
            )}
          </div>
        </div>
        <aside className="space-y-4 xl:sticky xl:top-24 xl:self-start">
          {(step === "audience" || step === "review") && plan.sets.map((s, i) => <EstimateCard key={s.key} plan={full} set={s} index={i} />)}
          {step !== "audience" && <AdPreview plan={plan} ad={previewAd} page={page} />}
          <div className="rounded-xl bg-info-soft p-4 text-sm text-fg">
            <Badge tone="info" className="mb-2">
              <T>Starts switched off</T>
            </Badge>
            <p>
              <T>After you create it, look it over and switch it on yourself. Meta reviews every ad first, usually within a day.</T>
            </p>
          </div>
        </aside>
      </div>
    </>
  )
}
