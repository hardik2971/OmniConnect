"use client"

import { useState } from "react"
import Link from "next/link"
import { useQuery } from "@tanstack/react-query"
import { ExternalLink, Lock, Save, ShoppingCart, Undo2, Clock, Wallet } from "lucide-react"
import { StatusBadge } from "@/components/ui/badge"
import { Button, buttonClass } from "@/components/ui/button"
import { Card, CardBody, CardHeader } from "@/components/ui/card"
import { Field, Input, Select } from "@/components/ui/input"
import { Switch } from "@/components/ui/switch"
import { Skeleton } from "@/components/ui/skeleton"
import { DataTable } from "@/components/shared/data-table"
import { PageHeader } from "@/components/shared/page-header"
import { StatCard } from "@/components/shared/stat-card"
import { ErrorState } from "@/components/shared/states"
import { CommerceNav } from "@/components/commerce/commerce-nav"
import { ShopifyConnectionCard, useCanManageStore, useShopifyStatus } from "@/components/commerce/shopify-shared"
import { useShopifyAddon } from "@/components/commerce/shopify-store-view"
import { shopifyApi, type ShopifyCart, type ShopifySettings } from "@/api/commerce.api"
import { useList } from "@/hooks/use-list"
import { useMutate } from "@/hooks/use-mutate"
import { formatCurrency, formatDate, humanize, timeAgo } from "@/lib/utils"
import { T, useT } from "@/lib/i18n"

const CART_STATUSES = ["pending", "processing", "recovered", "completed", "cancelled", "failed"]
const MIN_DELAY = 5
const MAX_DELAY = 1440

/** Keyed on the saved values, so it starts from them and resets after each save. */
function RecoveryForm({ settings, locked }: { settings: ShopifySettings; locked: boolean }) {
  const t = useT()
  const [enabled, setEnabled] = useState(!!settings.abandoned_cart_enabled)
  const [delay, setDelay] = useState(String(settings.abandoned_cart_delay_minutes ?? 60))
  const save = useMutate(
    () => shopifyApi.updateSettings({ abandoned_cart_enabled: enabled, abandoned_cart_delay_minutes: Math.min(MAX_DELAY, Math.max(MIN_DELAY, Math.round(Number(delay) || 60))) }),
    { success: "Cart recovery saved", invalidate: [["shopify", "settings"]] },
  )
  const dirty = enabled !== !!settings.abandoned_cart_enabled || Number(delay) !== settings.abandoned_cart_delay_minutes
  return (
    <form
      className="flex flex-col gap-4 sm:flex-row sm:items-end"
      onSubmit={(e) => {
        e.preventDefault()
        save.mutate()
      }}
    >
      <label className="flex h-10 items-center gap-3 text-sm sm:flex-1">
        <Switch checked={enabled} disabled={locked} onCheckedChange={setEnabled} label={t("Send cart recovery reminders")} />
        <T>Send a reminder to shoppers who leave checkout</T>
      </label>
      <Field label="Send it after (minutes)" htmlFor="cart-delay" hint={t("Between {min} and {max}.", { min: MIN_DELAY, max: MAX_DELAY })}>
        <Input id="cart-delay" type="number" min={MIN_DELAY} max={MAX_DELAY} value={delay} disabled={locked} onChange={(e) => setDelay(e.target.value)} className="w-32" />
      </Field>
      <Button type="submit" loading={save.isPending} disabled={locked || !dirty}>
        <Save /> Save
      </Button>
    </form>
  )
}

function RecoveryCard({ currency }: { currency: string }) {
  const t = useT()
  const settings = useQuery({ queryKey: ["shopify", "settings"], queryFn: shopifyApi.settings })
  const templates = useQuery({ queryKey: ["shopify", "templates"], queryFn: shopifyApi.templates })
  const addon = useShopifyAddon(true)
  const locked = addon.data && !addon.data.automations_active
  const canManage = useCanManageStore() // the store settings are administrator-only
  const template = (Array.isArray(templates.data) ? templates.data : []).find((x) => x.key === "abandonedCart")

  return (
    <Card className="mb-6">
      <CardHeader
        title="Cart recovery message"
        description={t("A WhatsApp reminder with a link back to the shopper's cart. Amounts show in {currency}.", { currency })}
        action={template ? <StatusBadge status={template.status} /> : undefined}
      />
      <CardBody>
        {settings.isLoading ? (
          <Skeleton className="h-12" />
        ) : settings.error ? (
          <ErrorState error={settings.error} onRetry={() => settings.refetch()} />
        ) : (
          <div className="space-y-3">
            {!canManage && <p className="rounded-lg bg-surface-2/60 px-3 py-2 text-sm text-muted"><T>Only administrators can change cart recovery.</T></p>}
            {locked && (
              <p className="flex flex-wrap items-center gap-2 rounded-lg bg-warning-soft px-3 py-2 text-sm text-warning">
                <Lock className="size-4" /> <T>Cart recovery needs Shopify automations.</T>
                <Link href="/commerce/shopify" className="font-medium underline">
                  <T>Turn them on</T>
                </Link>
              </p>
            )}
            {template && template.status !== "approved" && (
              <p className="rounded-lg bg-surface-2/60 px-3 py-2 text-sm text-muted">
                {t("The reminder template ({name}) is {status}. Reminders go out once Meta approves it.", { name: template.name, status: t(humanize(template.status)).toLowerCase() })}{" "}
                <Link href="/commerce/shopify" className="font-medium text-primary hover:underline">
                  <T>Manage templates</T>
                </Link>
              </p>
            )}
            {settings.data && (
              <RecoveryForm
                key={`${settings.data.abandoned_cart_enabled}-${settings.data.abandoned_cart_delay_minutes}`}
                settings={settings.data}
                locked={!!locked || !canManage}
              />
            )}
          </div>
        )}
      </CardBody>
    </Card>
  )
}

export function AbandonedCartsView() {
  const t = useT()
  const status = useShopifyStatus()
  const connected = !!status.data?.connected
  const [filter, setFilter] = useState("")
  const stats = useQuery({ queryKey: ["shopify", "stats"], queryFn: () => shopifyApi.stats(), enabled: connected })
  const list = useList<ShopifyCart>(["shopify", "abandoned"], (p) => shopifyApi.abandonedCheckouts(p), { enabled: connected, filters: { status: filter || undefined } })
  const currency = (stats.data?.currency || status.data?.currency || "USD").toUpperCase()
  const c = stats.data?.carts

  return (
    <>
      <PageHeader title="Abandoned carts" description="Shoppers who left your Shopify checkout, and whether a WhatsApp reminder brought them back." />
      <CommerceNav />
      {status.isLoading ? (
        <Skeleton className="h-32" />
      ) : !connected ? (
        <ShopifyConnectionCard description="Abandoned carts come from your Shopify store. Connect it to see them and send recovery reminders on WhatsApp." />
      ) : (
        <>
          <div className="mb-6 grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
            <StatCard label="Abandoned carts" value={c?.total} loading={stats.isLoading} icon={<ShoppingCart />} />
            <StatCard label="Waiting for a reminder" value={c?.pending} loading={stats.isLoading} icon={<Clock />} tone="warning" />
            <StatCard label="Recovered" value={c?.recovered} loading={stats.isLoading} icon={<Undo2 />} tone="accent" />
            <StatCard label="Recovered revenue" value={stats.data?.recovered_revenue} format={(n) => formatCurrency(n, currency)} loading={stats.isLoading} icon={<Wallet />} tone="info" />
          </div>
          <RecoveryCard currency={currency} />
          <DataTable<ShopifyCart>
            rows={list.items}
            rowKey={(r) => r.id}
            loading={list.isLoading}
            fetching={list.isFetching}
            error={list.error}
            onRetry={() => list.refetch()}
            pagination={list.pagination}
            onPageChange={list.setPage}
            search={list.search}
            onSearch={list.setSearch}
            searchPlaceholder="Search shoppers by name, phone or email"
            toolbar={
              <Select aria-label={t("Status")} value={filter} onChange={(e) => { setFilter(e.target.value); list.setPage(1) }} className="h-9 w-40">
                <option value="">All carts</option>
                {CART_STATUSES.map((s) => <option key={s} value={s}>{humanize(s)}</option>)}
              </Select>
            }
            empty={{ title: "No abandoned carts", description: "Carts left at checkout show up here with their recovery status." }}
            columns={[
              {
                key: "customer",
                header: "Shopper",
                cell: (r) => (
                  <div>
                    <p className="font-medium">{r.customer_name ?? t("Guest")}</p>
                    {(r.customer_phone || r.email) && <p className="text-xs text-muted">{r.customer_phone ?? r.email}</p>}
                  </div>
                ),
              },
              {
                key: "value",
                header: "Cart value",
                cell: (r) => <span className="tabular-nums">{formatCurrency(Number(r.total_price ?? 0), (r.currency || currency).toUpperCase())}</span>,
              },
              {
                key: "reminder",
                header: "Reminder",
                cell: (r) =>
                  r.recovery_sent_at ? (
                    <span className="text-muted">{t("Sent {time}", { time: timeAgo(r.recovery_sent_at) })}</span>
                  ) : r.scheduled_for && r.status === "pending" ? (
                    <span className="text-muted">{t("Due {date}", { date: formatDate(r.scheduled_for, true) })}</span>
                  ) : (
                    <span className="text-muted">{t("Not sent")}</span>
                  ),
              },
              { key: "status", header: "Outcome", cell: (r) => <StatusBadge status={r.status} /> },
              { key: "date", header: "Abandoned", hideOnMobile: true, cell: (r) => <span className="text-muted">{formatDate(r.created_at, true)}</span> },
              {
                key: "link",
                header: <span className="sr-only">{t("Cart link")}</span>,
                className: "text-right",
                cell: (r) =>
                  r.recovery_url ? (
                    <a href={r.recovery_url} target="_blank" rel="noreferrer" className={buttonClass("ghost", "sm")}>
                      <ExternalLink /> {t("Cart")}
                    </a>
                  ) : null,
              },
            ]}
          />
        </>
      )}
    </>
  )
}
