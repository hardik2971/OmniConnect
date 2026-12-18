"use client"

import { useState } from "react"
import { useQuery } from "@tanstack/react-query"
import { Copy, MoreHorizontal, Plus, Power, Trash2 } from "lucide-react"
import { toast } from "sonner"
import { Badge } from "@/components/ui/badge"
import { Button } from "@/components/ui/button"
import { Dialog } from "@/components/ui/dialog"
import { Select } from "@/components/ui/input"
import { Menu } from "@/components/ui/menu"
import { DataTable } from "@/components/shared/data-table"
import { PageHeader } from "@/components/shared/page-header"
import { confirm } from "@/components/shared/confirm"
import { CommerceNav } from "@/components/commerce/commerce-nav"
import { discountEnded, discountValue, money, useStoreCurrency } from "@/components/commerce/commerce-shared"
import { DiscountForm, DiscountStoreBadges } from "@/components/commerce/discount-form"
import { discountsApi, shopifyApi, wooApi } from "@/api/commerce.api"
import { useList } from "@/hooks/use-list"
import { useMutate } from "@/hooks/use-mutate"
import { formatDate, formatNumber } from "@/lib/utils"
import { translate, useT } from "@/lib/i18n"
import type { DiscountCode } from "@/types/models"

function copyCode(code: string) {
  navigator.clipboard.writeText(code).then(
    () => toast.success(translate("{code} copied", { code })),
    () => toast.error(translate("Couldn't copy the code")),
  )
}

export function DiscountsView() {
  const t = useT()
  const currency = useStoreCurrency()
  const [state, setState] = useState<"" | "active" | "ended">("")
  const [creating, setCreating] = useState(false)
  const woo = useQuery({ queryKey: ["woocommerce", "status"], queryFn: wooApi.status, staleTime: 60_000 })
  const shopify = useQuery({ queryKey: ["shopify", "status"], queryFn: shopifyApi.status, staleTime: 60_000 })
  const stores = [woo.data?.connected && "WooCommerce", shopify.data?.connected && shopify.data.permissions?.discounts && "Shopify"].filter((s): s is string => !!s)
  const list = useList<DiscountCode>(["discount-codes"], (p) => discountsApi.list(p), { filters: { state: state || undefined } })
  const inv = { invalidate: [["discount-codes"]] }
  const toggle = useMutate((d: DiscountCode) => discountsApi.setActive(d.id, !d.is_active), inv)
  const remove = useMutate((id: string) => discountsApi.remove(id), { success: "Discount code deleted", ...inv })
  const newButton = (
    <Button size="sm" onClick={() => setCreating(true)}>
      <Plus /> New code
    </Button>
  )

  return (
    <>
      <PageHeader
        title="Discounts"
        description={
          stores.length
            ? t("Promo codes for WhatsApp orders and orders you add yourself, and for checkout in your {stores} store. A customer can type a code in the chat, or you can send it to them.", { stores: stores.join(t(" and ")) })
            : t("Promo codes for WhatsApp orders and orders you add yourself. A customer can type a code in the chat, or you can send it to them.")
        }
      />
      <CommerceNav />
      <DataTable<DiscountCode>
        rows={list.items}
        rowKey={(d) => d.id}
        loading={list.isLoading}
        fetching={list.isFetching}
        error={list.error}
        onRetry={() => list.refetch()}
        pagination={list.pagination}
        onPageChange={list.setPage}
        search={list.search}
        onSearch={list.setSearch}
        searchPlaceholder="Search codes"
        toolbar={
          <>
            <Select aria-label={t("Show")} value={state} onChange={(e) => setState(e.target.value as typeof state)} className="h-9 w-32">
              <option value="">All codes</option>
              <option value="active">Active</option>
              <option value="ended">Ended</option>
            </Select>
            {newButton}
          </>
        }
        empty={{ title: state ? "No codes match" : "No discount codes yet", description: state ? undefined : "Make one and send it from any chat.", action: state ? undefined : newButton }}
        columns={[
          {
            key: "code",
            header: "Code",
            cell: (d) => (
              <div>
                <button type="button" onClick={() => copyCode(d.code)} title={t("Copy")} className="group inline-flex items-center gap-1.5 font-medium hover:text-primary">
                  {d.code} <Copy className="size-3.5 text-muted group-hover:text-primary" />
                </button>
                <p className="text-xs text-muted">{t("{amount} off", { amount: discountValue(d) })}</p>
              </div>
            ),
          },
          {
            key: "rules",
            header: "Rules",
            hideOnMobile: true,
            cell: (d) => (
              <span className="text-muted">
                {[
                  Number(d.min_order_amount) > 0 && t("Orders from {amount}", { amount: money(d.min_order_amount, d.currency, currency) }),
                  d.once_per_customer ? t("Once per customer") : t("Any number of times per customer"),
                ]
                  .filter(Boolean)
                  .join(", ")}
              </span>
            ),
          },
          {
            key: "used",
            header: "Used",
            cell: (d) => (
              <span className="tabular-nums">
                {formatNumber(d.uses_count ?? 0)}
                {d.max_uses !== null && <span className="text-muted"> {t("of {n}", { n: formatNumber(d.max_uses) })}</span>}
              </span>
            ),
          },
          { key: "expires", header: "Ends", hideOnMobile: true, cell: (d) => <span className="text-muted">{d.expires_at ? formatDate(d.expires_at, true) : t("No end date")}</span> },
          {
            key: "status",
            header: "Status",
            cell: (d) => (
              <div className="flex flex-wrap items-center gap-1.5">
                {discountEnded(d) ? <Badge dot>{d.is_active ? t("Expired") : t("Off")}</Badge> : <Badge tone="success" dot>{t("Active")}</Badge>}
                <DiscountStoreBadges d={d} />
              </div>
            ),
          },
          {
            key: "actions",
            header: <span className="sr-only">{t("Actions")}</span>,
            className: "w-12 text-right",
            cell: (d) => (
              <Menu
                portal
                trigger={(p) => (
                  <Button variant="ghost" size="icon-sm" aria-label={t("Actions for {name}", { name: d.code })} {...p}>
                    <MoreHorizontal />
                  </Button>
                )}
                items={[
                  { label: "Copy code", icon: <Copy />, onSelect: () => copyCode(d.code) },
                  { label: d.is_active ? "Turn off" : "Turn on", icon: <Power />, onSelect: () => toggle.mutate(d) },
                  {
                    label: "Delete",
                    icon: <Trash2 />,
                    danger: true,
                    onSelect: async () => {
                      if (await confirm({ title: t("Delete {name}?", { name: d.code }), description: "Customers who have it can't use it any more. Orders that used it keep their discount.", danger: true, confirmLabel: "Delete" }))
                        remove.mutate(d.id)
                    },
                  },
                ]}
              />
            ),
          },
        ]}
      />
      <Dialog open={creating} onClose={() => setCreating(false)} title="New discount code" description="The value can't be changed later, because customers may already have the code.">
        <DiscountForm onCreated={() => setCreating(false)} onCancel={() => setCreating(false)} />
      </Dialog>
    </>
  )
}
