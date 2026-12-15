"use client"

import { useState } from "react"
import Link from "next/link"
import { useRouter } from "next/navigation"
import { useQuery, useQueryClient } from "@tanstack/react-query"
import { MessagesSquare, MousePointerClick, Plus, RefreshCw, Settings2, Users, Wallet } from "lucide-react"
import { adsApi, type AdAccount, type AdCampaign } from "@/api/ads.api"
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
import { DataTable } from "@/components/shared/data-table"
import { PageHeader } from "@/components/shared/page-header"
import { StatCard } from "@/components/shared/stat-card"
import { EmptyState, ErrorState } from "@/components/shared/states"
import { budgetText, DAYS, DeliveryBadge, OnOffSwitch, useCanSpend } from "@/components/ads/ads-shared"
import { useConnectedAccount } from "@/hooks/use-connected-account"
import { useMutate } from "@/hooks/use-mutate"
import { T, useI18n, useT } from "@/lib/i18n"
import { formatCurrency, formatNumber } from "@/lib/utils"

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

function Results({ accountId, days }: { accountId: string; days: number }) {
  const t = useT()
  const language = useI18n((s) => s.language)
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
        <ChartCard title="Spending by day" data={byDay} series={[{ key: "spend", label: t("Spent") }]} loading={q.isLoading} />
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

function Campaigns({ account, days, canSpend }: { account: AdAccount; days: number; canSpend: boolean }) {
  const t = useT()
  const router = useRouter()
  const [search, setSearch] = useState("")
  const q = useQuery({ queryKey: ["ads", "campaigns", account.id, days], queryFn: () => adsApi.campaigns({ account_id: account.id, days }) })
  const rows = (q.data?.campaigns ?? []).filter((c) => c.name.toLowerCase().includes(search.trim().toLowerCase()))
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
      onRowClick={(c) => router.push(`/campaigns/ads/details?id=${c.id}`)}
      empty={{ title: "No ad campaigns yet", description: "Campaigns made here or in Meta Ads Manager show up in this list." }}
      columns={[
        {
          key: "name",
          header: "Campaign",
          cell: (c) => (
            <div className="min-w-0">
              <Link href={`/campaigns/ads/details?id=${c.id}`} onClick={(e) => e.stopPropagation()} className="block truncate font-medium hover:underline">
                {c.name}
              </Link>
              <p className="truncate text-xs text-muted">{budgetText(c.daily_budget, c.lifetime_budget, account.currency, t) ?? t("No budget set")}</p>
            </div>
          ),
        },
        { key: "status", header: "Status", hideOnMobile: true, cell: (c) => <DeliveryBadge status={c.status} /> },
        { key: "spend", header: "Spent", cell: (c) => <span className="tabular-nums">{formatCurrency(c.figures.spend, account.currency)}</span> },
        { key: "chats", header: "Chats", hideOnMobile: true, cell: (c) => <span className="tabular-nums">{formatNumber(c.figures.conversations)}</span> },
        { key: "per", header: "Per chat", hideOnMobile: true, cell: (c) => <span className="tabular-nums">{c.figures.cost_per_conversation === null ? "—" : formatCurrency(c.figures.cost_per_conversation, account.currency)}</span> },
        ...(canSpend
          ? [{
              key: "on",
              header: "On",
              cell: (c: AdCampaign) => (
                <span onClick={(e) => e.stopPropagation()}>
                  <OnOffSwitch id={c.id} name={c.name} isOn={c.is_on} budget={budgetText(c.daily_budget, c.lifetime_budget, account.currency, t)} />
                </span>
              ),
            }]
          : []),
      ]}
    />
  )
}

export function AdsView() {
  const t = useT()
  const qc = useQueryClient()
  const canSpend = useCanSpend()
  const [tab, setTab] = useState<"campaigns" | "results">("campaigns")
  const [days, setDays] = useState(30)
  const [picked, setPicked] = useState("")
  const [choosing, setChoosing] = useState(false)
  const accounts = useQuery({ queryKey: ["ads", "accounts"], queryFn: adsApi.accounts })
  const account = accounts.data?.find((a) => a.id === picked) ?? accounts.data?.[0]
  const refresh = useMutate(
    async () => {
      const p = { account_id: account!.id, days, fresh: 1 as const }
      await Promise.all([adsApi.campaigns(p), adsApi.analytics(p)])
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
            <Tabs<"campaigns" | "results"> value={tab} onChange={setTab} items={[{ value: "campaigns", label: "Campaigns" }, { value: "results", label: "Results" }]} />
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
          {tab === "campaigns" ? <Campaigns account={account} days={days} canSpend={canSpend} /> : <Results accountId={account.id} days={days} />}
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
