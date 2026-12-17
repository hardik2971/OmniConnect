"use client"

import { useState } from "react"
import Link from "next/link"
import { useRouter } from "next/navigation"
import { useQuery, useQueryClient } from "@tanstack/react-query"
import { Image as ImageIcon, MessagesSquare, MousePointerClick, Pencil, Plus, RefreshCw, Settings2, Trash2, Users, Wallet } from "lucide-react"
import { adDraftsApi, adsApi, type AdAccount, type AdCampaign, type AdFigures, type AdRow, type AdSetRow } from "@/api/ads.api"
import { Badge } from "@/components/ui/badge"
import { Button, buttonClass } from "@/components/ui/button"
import { Card, CardBody, CardHeader } from "@/components/ui/card"
import { Dialog } from "@/components/ui/dialog"
import { Select } from "@/components/ui/input"
import { SkeletonRows } from "@/components/ui/skeleton"
import { Tabs } from "@/components/ui/tabs"
import { CampaignsNav } from "@/components/campaigns/campaigns-nav"
import { MetaAccountCard } from "@/components/connectors/meta-account"
import { ChartCard } from "@/components/shared/charts"
import { confirm } from "@/components/shared/confirm"
import { DataTable, type Column } from "@/components/shared/data-table"
import { PageHeader } from "@/components/shared/page-header"
import { StatCard } from "@/components/shared/stat-card"
import { EmptyState, ErrorState } from "@/components/shared/states"
import { budgetText, DAYS, DeliveryBadge, deliveryLabel, objectiveLabel, OnOffSwitch, useCanSpend } from "@/components/ads/ads-shared"
import { useConnectedAccount } from "@/hooks/use-connected-account"
import { useMutate } from "@/hooks/use-mutate"
import { T, useI18n, useT } from "@/lib/i18n"
import { formatCurrency, formatDate, formatNumber, formatPercent } from "@/lib/utils"

function AccountsDialog({ accounts, onClose }: { accounts: AdAccount[]; onClose: () => void }) {
  const t = useT()
  const q = useQuery({ queryKey: ["ads", "available"], queryFn: adsApi.available })
  const inv = { invalidate: [["ads"]] }
  const link = useMutate((id: string) => adsApi.link(id), { success: "Ad account added", ...inv })
  const unlink = useMutate((id: string) => adsApi.unlink(id), { success: "Ad account removed", ...inv })
  const main = useMutate((id: string) => adsApi.makeDefault(id), inv)
  return (
    <Dialog open onClose={onClose} title="Ad accounts" description="Choose the accounts to show in this workspace. Nothing changes at Meta.">
      {q.isLoading ? (
        <SkeletonRows rows={3} />
      ) : q.error ? (
        <ErrorState error={q.error} onRetry={() => q.refetch()} />
      ) : !q.data?.length ? (
        <EmptyState compact title="No ad accounts found" description="The person who signed in with Facebook can't open any ad account. Give them access in Meta Business settings, then sign in again." />
      ) : (
        <ul className="divide-y divide-border">
          {q.data.map((a) => {
            const mine = accounts.find((x) => x.external_id === a.external_id)
            return (
              <li key={a.external_id} className="flex flex-wrap items-center gap-2 py-3 text-sm">
                <div className="min-w-0 flex-1">
                  <p className="truncate font-medium">{a.name}</p>
                  <p className="truncate text-xs text-muted">{[a.business_name, a.currency, a.external_id.replace("act_", "")].filter(Boolean).join(", ")}</p>
                </div>
                {mine?.is_default && (
                  <Badge tone="primary">
                    <T>Shown first</T>
                  </Badge>
                )}
                {mine && !mine.is_default && (
                  <Button variant="ghost" size="sm" loading={main.isPending && main.variables === mine.id} onClick={() => main.mutate(mine.id)}>
                    Show first
                  </Button>
                )}
                {mine ? (
                  <Button
                    variant="outline"
                    size="sm"
                    loading={unlink.isPending && unlink.variables === mine.id}
                    onClick={async () => {
                      if (await confirm({ title: t("Remove {name}?", { name: a.name }), description: "It only disappears from this workspace. The ads go on at Meta.", confirmLabel: "Remove" })) unlink.mutate(mine.id)
                    }}
                  >
                    Remove
                  </Button>
                ) : (
                  <Button size="sm" loading={link.isPending && link.variables === a.external_id} onClick={() => link.mutate(a.external_id)}>
                    Add
                  </Button>
                )}
              </li>
            )
          })}
        </ul>
      )}
    </Dialog>
  )
}

type ChartView = "spend" | "reach" | "cost"

function Results({ accountId, days }: { accountId: string; days: number }) {
  const t = useT()
  const language = useI18n((s) => s.language)
  const [view, setView] = useState<ChartView>("spend")
  const q = useQuery({ queryKey: ["ads", "analytics", accountId, days], queryFn: () => adsApi.analytics({ account_id: accountId, days }) })
  if (q.error) return <ErrorState error={q.error} onRetry={() => q.refetch()} />
  const d = q.data
  const currency = d?.currency ?? "USD"
  const byDay = d?.by_day.map((x) => ({ ...x, date: new Date(`${x.date}T12:00:00`).toLocaleDateString(language, { day: "numeric", month: "short" }) }))
  const steps: [string, number][] = d ? [["Clicked an ad", d.totals.link_clicks], ["Started a chat", d.funnel.chats], ["Different people", d.funnel.people], ["Placed an order", d.funnel.ordered]] : []
  const most = Math.max(1, ...steps.map(([, n]) => n))
  return (
    <div className="space-y-6">
      <div className="grid grid-cols-2 gap-4 xl:grid-cols-4">
        <StatCard label="Spent" value={d?.totals.spend} format={(n) => formatCurrency(n, currency)} loading={q.isLoading} icon={<Wallet />} />
        <StatCard label="Chats started" value={d?.totals.conversations} loading={q.isLoading} icon={<MessagesSquare />} tone="accent" hint={d?.totals.cost_per_conversation ? t("{amount} each", { amount: formatCurrency(d.totals.cost_per_conversation, currency) }) : undefined} />
        <StatCard label="Clicks" value={d?.totals.link_clicks} loading={q.isLoading} icon={<MousePointerClick />} tone="info" hint={d ? t("{rate}% of views", { rate: d.totals.ctr }) : undefined} />
        <StatCard label="People reached" value={d?.totals.reach} loading={q.isLoading} icon={<Users />} tone="warning" />
      </div>
      <div className="grid grid-cols-1 gap-6 xl:grid-cols-2">
        <ChartCard
          title={view === "spend" ? "Spending by day" : view === "reach" ? "Clicks and reach by day" : "Cost per chat by day"}
          data={byDay}
          series={
            view === "spend"
              ? [{ key: "spend", label: t("Spent") }]
              : view === "reach"
                ? [{ key: "reach", label: t("People reached"), color: "var(--warning)" }, { key: "link_clicks", label: t("Clicks"), color: "var(--info)" }]
                : [{ key: "cost_per_conversation", label: t("Per chat"), color: "var(--accent)" }]
          }
          loading={q.isLoading}
          action={
            <Tabs<ChartView>
              size="sm"
              value={view}
              onChange={setView}
              items={[{ value: "spend", label: "Spending" }, { value: "reach", label: "Clicks and reach" }, { value: "cost", label: "Cost per chat" }]}
            />
          }
        />
        <ChartCard title="Chats by day" data={byDay} series={[{ key: "conversations", label: t("Chats"), color: "var(--accent)" }]} kind="bar" loading={q.isLoading} />
      </div>
      <Card>
        <CardHeader title="From ad to order" description="Clicks come from Meta. The other steps are counted from your own chats and orders, so they can differ from Meta's figures." />
        <CardBody>
          {q.isLoading ? (
            <SkeletonRows rows={4} />
          ) : (
            <ol className="space-y-3">
              {steps.map(([label, n]) => (
                <li key={label} className="grid grid-cols-[minmax(0,1fr)_auto] gap-x-3 gap-y-1 text-sm">
                  <span>{t(label)}</span>
                  <span className="font-medium tabular-nums">{formatNumber(n)}</span>
                  <span className="col-span-2 h-2 overflow-hidden rounded-full bg-surface-2">
                    <span className="block h-full rounded-full bg-primary" style={{ width: `${(n / most) * 100}%` }} />
                  </span>
                </li>
              ))}
            </ol>
          )}
        </CardBody>
      </Card>
    </div>
  )
}

/** Statuses that appear in the rows, for the filter. */
function StatusFilter({ statuses, value, onChange }: { statuses: string[]; value: string; onChange: (v: string) => void }) {
  const t = useT()
  return (
    <Select aria-label="Status" className="h-9 w-44" value={value} onChange={(e) => onChange(e.target.value)}>
      <option value="">Any status</option>
      {[...new Set(statuses)].sort().map((s) => (
        <option key={s} value={s}>
          {t(deliveryLabel(s))}
        </option>
      ))}
    </Select>
  )
}

/** Figure columns shared by campaigns, ad sets and ads. */
function figureColumns<T extends { figures: AdFigures }>(currency: string): Column<T>[] {
  return [
    { key: "spend", header: "Spent", cell: (r) => <span className="tabular-nums">{formatCurrency(r.figures.spend, currency)}</span> },
    { key: "chats", header: "Chats", hideOnMobile: true, cell: (r) => <span className="tabular-nums">{formatNumber(r.figures.conversations)}</span> },
    { key: "per", header: "Per chat", hideOnMobile: true, cell: (r) => <span className="tabular-nums">{r.figures.cost_per_conversation === null ? "—" : formatCurrency(r.figures.cost_per_conversation, currency)}</span> },
    { key: "clicks", header: "Clicks", hideOnMobile: true, cell: (r) => <span className="tabular-nums">{formatNumber(r.figures.link_clicks)}</span> },
    { key: "ctr", header: "CTR", hideOnMobile: true, cell: (r) => <span className="tabular-nums">{formatPercent(r.figures.ctr, 2)}</span> },
  ]
}

function onOffColumn<T extends { id: string; name: string; is_on: boolean }>(budget: (r: T) => string | null): Column<T> {
  return {
    key: "on",
    header: "On",
    cell: (r) => (
      <span onClick={(e) => e.stopPropagation()}>
        <OnOffSwitch id={r.id} name={r.name} isOn={r.is_on} budget={budget(r)} />
      </span>
    ),
  }
}

const matches = (r: { name: string; status: string }, search: string, status: string) => r.name.toLowerCase().includes(search.trim().toLowerCase()) && (!status || r.status === status)

function Campaigns({ account, days, canSpend }: { account: AdAccount; days: number; canSpend: boolean }) {
  const t = useT()
  const router = useRouter()
  const [search, setSearch] = useState("")
  const [status, setStatus] = useState("")
  const q = useQuery({ queryKey: ["ads", "campaigns", account.id, days], queryFn: () => adsApi.campaigns({ account_id: account.id, days }) })
  const all = q.data?.campaigns ?? []
  const rows = all.filter((c) => matches(c, search, status))
  const budget = (c: AdCampaign) => budgetText(c.daily_budget, c.lifetime_budget, account.currency, t)
  return (
    <DataTable<AdCampaign>
      rows={rows}
      rowKey={(c) => c.id}
      loading={q.isLoading}
      fetching={q.isFetching}
      error={q.error}
      onRetry={() => q.refetch()}
      search={search}
      onSearch={setSearch}
      searchPlaceholder="Search campaigns"
      toolbar={<StatusFilter statuses={all.map((c) => c.status)} value={status} onChange={setStatus} />}
      onRowClick={(c) => router.push(`/campaigns/ads/details?id=${c.id}`)}
      empty={status || search ? { title: "No campaigns match" } : { title: "No ad campaigns yet", description: "Campaigns made here or in Meta Ads Manager show up in this list." }}
      columns={[
        {
          key: "name",
          header: "Campaign",
          cell: (c) => (
            <div className="min-w-0">
              <Link href={`/campaigns/ads/details?id=${c.id}`} onClick={(e) => e.stopPropagation()} className="block truncate font-medium hover:underline">
                {c.name}
              </Link>
              <p className="truncate text-xs text-muted">{t("{count} ad sets", { count: c.ad_sets })}</p>
            </div>
          ),
        },
        { key: "status", header: "Status", hideOnMobile: true, cell: (c) => <DeliveryBadge status={c.status} /> },
        { key: "objective", header: "Objective", hideOnMobile: true, cell: (c) => (objectiveLabel(c.objective) ? t(objectiveLabel(c.objective)!) : <span className="text-muted">—</span>) },
        { key: "budget", header: "Budget", hideOnMobile: true, cell: (c) => budget(c) ?? <span className="text-muted">—</span> },
        ...figureColumns<AdCampaign>(account.currency),
        ...(canSpend ? [onOffColumn<AdCampaign>(budget)] : []),
      ]}
    />
  )
}

/** Every ad set of the account, across campaigns. */
function AdSets({ account, days, canSpend }: { account: AdAccount; days: number; canSpend: boolean }) {
  const t = useT()
  const router = useRouter()
  const [search, setSearch] = useState("")
  const [status, setStatus] = useState("")
  const q = useQuery({ queryKey: ["ads", "ad-sets", account.id, days], queryFn: () => adsApi.adSets({ account_id: account.id, days }) })
  const all = q.data?.ad_sets ?? []
  const budget = (s: AdSetRow) => budgetText(s.daily_budget, s.lifetime_budget, account.currency, t)
  return (
    <DataTable<AdSetRow>
      rows={all.filter((s) => matches(s, search, status))}
      rowKey={(s) => s.id}
      loading={q.isLoading}
      fetching={q.isFetching}
      error={q.error}
      onRetry={() => q.refetch()}
      search={search}
      onSearch={setSearch}
      searchPlaceholder="Search ad sets"
      toolbar={<StatusFilter statuses={all.map((s) => s.status)} value={status} onChange={setStatus} />}
      onRowClick={(s) => s.campaign && router.push(`/campaigns/ads/details?id=${s.campaign.id}`)}
      empty={status || search ? { title: "No ad sets match" } : { title: "No ad sets yet", description: "Each campaign has one or more ad sets: who sees the ads, and the budget." }}
      columns={[
        {
          key: "name",
          header: "Ad set",
          cell: (s) => (
            <div className="min-w-0">
              <p className="truncate font-medium">{s.name}</p>
              <p className="truncate text-xs text-muted">{s.campaign?.name ?? "—"}</p>
            </div>
          ),
        },
        { key: "status", header: "Status", hideOnMobile: true, cell: (s) => <DeliveryBadge status={s.status} /> },
        { key: "budget", header: "Budget", hideOnMobile: true, cell: (s) => budget(s) ?? <span className="text-muted">{t("Set on the campaign")}</span> },
        ...figureColumns<AdSetRow>(account.currency),
        ...(canSpend ? [onOffColumn<AdSetRow>(budget)] : []),
      ]}
    />
  )
}

/** Every ad of the account, across campaigns and ad sets. */
function Ads({ account, days, canSpend }: { account: AdAccount; days: number; canSpend: boolean }) {
  const router = useRouter()
  const [search, setSearch] = useState("")
  const [status, setStatus] = useState("")
  const q = useQuery({ queryKey: ["ads", "ads", account.id, days], queryFn: () => adsApi.ads({ account_id: account.id, days }) })
  const all = q.data?.ads ?? []
  return (
    <DataTable<AdRow>
      rows={all.filter((a) => matches(a, search, status))}
      rowKey={(a) => a.id}
      loading={q.isLoading}
      fetching={q.isFetching}
      error={q.error}
      onRetry={() => q.refetch()}
      search={search}
      onSearch={setSearch}
      searchPlaceholder="Search ads"
      toolbar={<StatusFilter statuses={all.map((a) => a.status)} value={status} onChange={setStatus} />}
      onRowClick={(a) => a.campaign && router.push(`/campaigns/ads/details?id=${a.campaign.id}`)}
      empty={status || search ? { title: "No ads match" } : { title: "No ads yet" }}
      columns={[
        {
          key: "name",
          header: "Ad",
          cell: (a) => (
            <div className="flex min-w-0 items-center gap-3">
              {a.thumbnail_url ? (
                // eslint-disable-next-line @next/next/no-img-element
                <img src={a.thumbnail_url} alt="" className="size-10 shrink-0 rounded-lg object-cover" />
              ) : (
                <span className="flex size-10 shrink-0 items-center justify-center rounded-lg bg-surface-2 text-muted">
                  <ImageIcon className="size-4" />
                </span>
              )}
              <div className="min-w-0">
                <p className="truncate font-medium">{a.name}</p>
                <p className="truncate text-xs text-muted">{[a.campaign?.name, a.ad_set?.name].filter(Boolean).join(" · ")}</p>
              </div>
            </div>
          ),
        },
        { key: "status", header: "Status", hideOnMobile: true, cell: (a) => <DeliveryBadge status={a.status} /> },
        ...figureColumns<AdRow>(account.currency),
        ...(canSpend ? [onOffColumn<AdRow>(() => null)] : []),
      ]}
    />
  )
}

/** New ads that were saved before they were finished. Nothing of these is at Meta yet. */
function Drafts() {
  const t = useT()
  const q = useQuery({ queryKey: ["ads", "drafts"], queryFn: adDraftsApi.list })
  const remove = useMutate((id: string) => adDraftsApi.remove(id), { success: "Draft deleted", invalidate: [["ads", "drafts"]] })
  const drafts = q.data?.items ?? []
  if (!drafts.length) return null
  return (
    <Card className="mb-4">
      <CardHeader title="Drafts" description="Saved here only. Meta sees nothing until you create the campaign." />
      <CardBody>
        <ul className="divide-y divide-border">
          {drafts.map((d) => (
            <li key={d.id} className="flex flex-wrap items-center gap-2 py-2.5 text-sm">
              <div className="min-w-0 flex-1">
                <p className="truncate font-medium">{d.name || t("Untitled draft")}</p>
                <p className="truncate text-xs text-muted">{t("Saved {time}", { time: formatDate(d.updated_at, true) })}</p>
              </div>
              <Link href={`/campaigns/ads/new?draft=${d.id}`} className={buttonClass("outline", "sm")}>
                <Pencil /> <T>Go on</T>
              </Link>
              <Button
                variant="ghost"
                size="icon-sm"
                aria-label={t("Delete {name}", { name: d.name || t("Untitled draft") })}
                loading={remove.isPending && remove.variables === d.id}
                onClick={async () => {
                  if (await confirm({ title: "Delete this draft?", description: "This can't be undone.", danger: true, confirmLabel: "Delete" })) remove.mutate(d.id)
                }}
              >
                {!(remove.isPending && remove.variables === d.id) && <Trash2 />}
              </Button>
            </li>
          ))}
        </ul>
      </CardBody>
    </Card>
  )
}

type Tab = "campaigns" | "ad-sets" | "ads" | "results"

export function AdsView() {
  const t = useT()
  const qc = useQueryClient()
  const canSpend = useCanSpend()
  const [tab, setTab] = useState<Tab>("campaigns")
  const [days, setDays] = useState(30)
  const [picked, setPicked] = useState("")
  const [choosing, setChoosing] = useState(false)
  const accounts = useQuery({ queryKey: ["ads", "accounts"], queryFn: adsApi.accounts })
  const account = accounts.data?.find((a) => a.id === picked) ?? accounts.data?.[0]
  const refresh = useMutate(
    async () => {
      const p = { account_id: account!.id, days, fresh: 1 as const }
      await Promise.all([adsApi.campaigns(p), adsApi.adSets(p), adsApi.ads(p), adsApi.analytics(p)])
    },
    { invalidate: [["ads"]] },
  )
  return (
    <>
      <PageHeader
        title="Meta ads"
        description="Facebook and Instagram ads that start a WhatsApp chat with you."
        actions={
          canSpend && account ? (
            <Link href="/campaigns/ads/new" className={buttonClass()}>
              <Plus /> <T>New ad campaign</T>
            </Link>
          ) : undefined
        }
      />
      <CampaignsNav />
      <div className="mt-6" />
      {canSpend && <MetaSignIn />}
      {accounts.isLoading ? (
        <SkeletonRows rows={5} />
      ) : accounts.error ? (
        <ErrorState error={accounts.error} onRetry={() => accounts.refetch()} />
      ) : !account ? (
        <Card>
          <EmptyState
            title="No ad account yet"
            description={canSpend ? "Sign in with Facebook, then choose the ad account to show here." : "Ask an owner or administrator to add your Meta ad account."}
            action={
              canSpend ? (
                <Button onClick={() => setChoosing(true)}>
                  <Plus /> Add an ad account
                </Button>
              ) : undefined
            }
          />
        </Card>
      ) : (
        <>
          <div className="mb-4 flex flex-wrap items-center gap-2">
            <Tabs<Tab>
              value={tab}
              onChange={setTab}
              items={[
                { value: "campaigns", label: "Campaigns" },
                { value: "ad-sets", label: "Ad sets" },
                { value: "ads", label: "Ads" },
                { value: "results", label: "Results" },
              ]}
            />
            <div className="ml-auto flex flex-wrap items-center gap-2">
              {accounts.data!.length > 1 && (
                <div className="w-48">
                  <Select aria-label="Ad account" className="h-9" value={account.id} onChange={(e) => setPicked(e.target.value)}>
                    {accounts.data!.map((a) => (
                      <option key={a.id} value={a.id}>
                        {a.name}
                      </option>
                    ))}
                  </Select>
                </div>
              )}
              <div className="w-36">
                <Select aria-label="Period" className="h-9" value={days} onChange={(e) => setDays(Number(e.target.value))}>
                  {DAYS.map((d) => (
                    <option key={d.value} value={d.value}>
                      {d.label}
                    </option>
                  ))}
                </Select>
              </div>
              <Button variant="outline" size="icon-sm" aria-label="Get the newest figures from Meta" title={t("Figures are up to 5 minutes old")} loading={refresh.isPending} onClick={() => refresh.mutate(undefined)}>
                {!refresh.isPending && <RefreshCw />}
              </Button>
              {canSpend && (
                <Button variant="outline" size="sm" onClick={() => setChoosing(true)}>
                  <Settings2 /> Ad accounts
                </Button>
              )}
            </div>
          </div>
          {tab === "campaigns" && (
            <>
              {canSpend && <Drafts />}
              <Campaigns account={account} days={days} canSpend={canSpend} />
            </>
          )}
          {tab === "ad-sets" && <AdSets account={account} days={days} canSpend={canSpend} />}
          {tab === "ads" && <Ads account={account} days={days} canSpend={canSpend} />}
          {tab === "results" && <Results accountId={account.id} days={days} />}
        </>
      )}
      {choosing && (
        <AccountsDialog
          accounts={accounts.data ?? []}
          onClose={() => {
            setChoosing(false)
            qc.invalidateQueries({ queryKey: ["ads"] })
          }}
        />
      )}
    </>
  )
}

/** Shown until Facebook works; the settings page always has it. */
function MetaSignIn() {
  const { account } = useConnectedAccount("meta")
  return !account || (account.connected && !account.last_error) ? null : <MetaAccountCard why="Needed to see and make ads." />
}
