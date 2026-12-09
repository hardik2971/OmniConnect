"use client"

/* eslint-disable @next/next/no-img-element */
import { useMemo, useState } from "react"
import { useQuery } from "@tanstack/react-query"
import { Link2, Package, RefreshCw, Unplug, UploadCloud } from "lucide-react"
import { toast } from "sonner"
import { Badge, StatusBadge } from "@/components/ui/badge"
import { Button } from "@/components/ui/button"
import { Card, CardBody, CardHeader } from "@/components/ui/card"
import { Field, Input, Select } from "@/components/ui/input"
import { Skeleton } from "@/components/ui/skeleton"
import { CrudSection } from "@/components/shared/crud-page"
import { PageHeader } from "@/components/shared/page-header"
import { ErrorState } from "@/components/shared/states"
import { confirm } from "@/components/shared/confirm"
import type { FieldDef } from "@/components/shared/resource-form"
import { CommerceNav } from "@/components/commerce/commerce-nav"
import { CURRENCY_OPTIONS, money, useStoreCurrency } from "@/components/commerce/commerce-shared"
import { catalogApi, productsApi, type CatalogSyncResult } from "@/api/commerce.api"
import { useMutate } from "@/hooks/use-mutate"
import { formatDate, formatNumber } from "@/lib/utils"
import type { Product } from "@/types/models"

function productFields(currency: string): FieldDef[] {
  return [
    { name: "name", label: "Product name", required: true, full: true },
    { name: "price", label: "Price", type: "number", required: true, min: 0.01 },
    { name: "sale_price", label: "Sale price", type: "number", min: 0, hint: "Optional. What customers pay instead of the price." },
    { name: "currency", label: "Currency", type: "select", options: CURRENCY_OPTIONS, defaultValue: currency, placeholder: `Store currency (${currency})` },
    { name: "stock", label: "Stock", type: "number", min: 0, hint: "Leave empty if you don't track stock." },
    { name: "sku", label: "SKU" },
    { name: "retailer_id", label: "Catalog content ID", hint: "The item's ID in your WhatsApp catalog. Leave empty to use the SKU." },
    { name: "image_url", label: "Image URL", type: "url", full: true, hint: "Needed to show the product in your WhatsApp catalog." },
    { name: "description", label: "Description", type: "textarea" },
    { name: "is_active", label: "Visible to customers", type: "switch", defaultValue: true },
  ]
}

/** API row → form values (decimal strings → numbers, nulls → empty inputs). */
function toForm(p: Product): Record<string, unknown> {
  const num = (v: unknown) => (v === null || v === undefined || v === "" ? "" : Number(v))
  return {
    name: p.name,
    price: num(p.price),
    sale_price: num(p.sale_price),
    currency: p.currency ?? "",
    stock: num(p.stock),
    sku: p.sku ?? "",
    retailer_id: p.retailer_id ?? "",
    image_url: p.image_url ?? "",
    description: p.description ?? "",
    is_active: p.is_active !== false,
  }
}

function syncToast(r: CatalogSyncResult) {
  if (r.failed === 0) toast.success(`Synced ${r.synced} product${r.synced === 1 ? "" : "s"} to your WhatsApp catalog`)
  else toast.warning(`Synced ${r.synced}. ${r.failed} need attention: ${Object.values(r.errors)[0] ?? "see the WhatsApp column"}`)
}

function MetaCatalogCard() {
  const q = useQuery({ queryKey: ["catalog"], queryFn: catalogApi.get })
  const sets = useQuery({ queryKey: ["catalog", "sets"], queryFn: catalogApi.sets, enabled: !!q.data?.connected })
  const [catalogId, setCatalogId] = useState("")
  const connect = useMutate((id: string) => catalogApi.connect({ catalog_id: id }), { success: "Catalog connected", invalidate: [["catalog"], ["checkout", "storefront"]] })
  const disconnect = useMutate(() => catalogApi.disconnect(), { success: "Catalog disconnected", invalidate: [["catalog"], ["checkout", "storefront"]] })
  const available = Array.isArray(q.data?.available) ? q.data.available : []
  const setRows = Array.isArray(sets.data) ? sets.data : []

  return (
    <Card className="mb-6">
      <CardHeader
        title="WhatsApp catalog"
        description="Connect your Meta commerce catalog so customers can browse and order inside WhatsApp."
        action={q.data?.connected ? <Badge tone="success" dot>Connected</Badge> : <Badge>Not connected</Badge>}
      />
      <CardBody>
        {q.isLoading ? (
          <Skeleton className="h-10 w-full" />
        ) : q.error ? (
          <ErrorState error={q.error} onRetry={() => q.refetch()} />
        ) : q.data?.connected ? (
          <div className="space-y-4">
            <div className="flex flex-wrap items-center justify-between gap-3">
              <div>
                <p className="text-sm font-medium">{q.data.catalog_name ?? "Meta catalog"}</p>
                <p className="text-xs text-muted">
                  Catalog ID {q.data.catalog_id}
                  {q.data.connected_at && ` · connected ${formatDate(q.data.connected_at)}`}
                </p>
              </div>
              <Button
                variant="outline"
                size="sm"
                loading={disconnect.isPending}
                onClick={async () => {
                  if (await confirm({ title: "Disconnect this catalog?", description: "Product messages will stop working until you connect a catalog again.", danger: true, confirmLabel: "Disconnect" }))
                    disconnect.mutate()
                }}
              >
                <Unplug /> Disconnect
              </Button>
            </div>
            <div>
              <p className="mb-2 text-[13px] font-medium text-muted">Product sets</p>
              {sets.isLoading ? (
                <Skeleton className="h-8 w-1/2" />
              ) : sets.error ? (
                <p className="text-sm text-muted">Product sets couldn&apos;t be loaded from Meta.</p>
              ) : setRows.length === 0 ? (
                <p className="text-sm text-muted">This catalog has no product sets yet.</p>
              ) : (
                <div className="flex flex-wrap gap-2">
                  {setRows.map((s) => (
                    <Badge key={s.id} tone="primary">
                      {s.name}
                      {typeof s.product_count === "number" && ` (${formatNumber(s.product_count)})`}
                    </Badge>
                  ))}
                </div>
              )}
            </div>
          </div>
        ) : (
          <form
            className="flex flex-col gap-3 sm:flex-row sm:items-end"
            onSubmit={(e) => {
              e.preventDefault()
              if (catalogId.trim()) connect.mutate(catalogId.trim())
            }}
          >
            {available.length > 0 ? (
              <Field label="Catalog" hint="Catalogs your WhatsApp Business account can use." className="flex-1" htmlFor="catalog-pick">
                <Select id="catalog-pick" value={catalogId} onChange={(e) => setCatalogId(e.target.value)}>
                  <option value="">Choose a catalog…</option>
                  {available.map((c) => (
                    <option key={c.id} value={c.id}>
                      {c.name}
                      {typeof c.product_count === "number" ? ` (${formatNumber(c.product_count)} products)` : ""}
                    </option>
                  ))}
                </Select>
              </Field>
            ) : (
              <Field label="Catalog ID" hint={q.data?.error ?? "Find it in Meta Commerce Manager under Catalog settings."} className="flex-1" htmlFor="catalog-id">
                <Input id="catalog-id" value={catalogId} inputMode="numeric" onChange={(e) => setCatalogId(e.target.value.replace(/\D/g, ""))} placeholder="e.g. 1234567890" />
              </Field>
            )}
            <Button type="submit" loading={connect.isPending} disabled={!catalogId.trim()}>
              <Link2 /> Connect catalog
            </Button>
          </form>
        )}
      </CardBody>
    </Card>
  )
}

function SyncBadge({ p }: { p: Product }) {
  if (p.meta_sync_error)
    return (
      <span title={p.meta_sync_error}>
        <Badge tone="warning" dot>Needs attention</Badge>
      </span>
    )
  if (p.meta_synced_at)
    return (
      <span title={`Synced ${formatDate(p.meta_synced_at, true)}`}>
        <Badge tone="success" dot>Synced</Badge>
      </span>
    )
  return <Badge>Not synced</Badge>
}

export function CatalogView() {
  const currency = useStoreCurrency()
  const fields = useMemo(() => productFields(currency), [currency])
  const catalog = useQuery({ queryKey: ["catalog"], queryFn: catalogApi.get })
  const connected = !!catalog.data?.connected
  const syncAll = useMutate(() => productsApi.catalogSync(), { invalidate: [["products"]], onSuccess: syncToast })
  const syncOne = useMutate((id: string) => productsApi.catalogSync([id]), { invalidate: [["products"]], onSuccess: syncToast })

  return (
    <>
      <PageHeader title="Commerce" description="Products, orders and payments that run through WhatsApp." />
      <CommerceNav />
      <MetaCatalogCard />
      <CrudSection<Product>
        queryKey={["products"]}
        api={productsApi}
        entity="Product"
        fields={fields}
        toForm={toForm}
        formSize="lg"
        toolbar={
          <Button
            size="sm"
            variant="outline"
            disabled={!connected}
            title={connected ? undefined : "Connect your WhatsApp catalog first"}
            loading={syncAll.isPending}
            onClick={() => syncAll.mutate()}
          >
            <UploadCloud /> Sync to WhatsApp
          </Button>
        }
        rowActions={(p) => [{ label: "Sync to WhatsApp", icon: <RefreshCw />, onSelect: () => syncOne.mutate(p.id), hidden: !connected }]}
        empty={{ title: "No products yet", description: "Add products to send them in chats, chatbots and campaigns." }}
        columns={[
          {
            key: "name",
            header: "Product",
            sortable: true,
            cell: (p) => (
              <div className="flex items-center gap-3">
                <span className="flex size-10 shrink-0 items-center justify-center overflow-hidden rounded-lg bg-surface-2 text-muted">
                  {p.image_url ? <img src={p.image_url} alt="" className="size-full object-cover" /> : <Package className="size-4" />}
                </span>
                <div className="min-w-0">
                  <p className="truncate font-medium">{p.name}</p>
                  {p.sku && <p className="text-xs text-muted">SKU {p.sku}</p>}
                </div>
              </div>
            ),
          },
          {
            key: "price",
            header: "Price",
            sortable: true,
            cell: (p) => {
              const sale = p.sale_price !== null && p.sale_price !== undefined && Number(p.sale_price) > 0 ? Number(p.sale_price) : null
              return (
                <div className="tabular-nums">
                  {sale !== null ? (
                    <>
                      <span className="font-medium">{money(sale, p.currency, currency)}</span>{" "}
                      <span className="text-xs text-muted line-through">{money(p.price, p.currency, currency)}</span>
                    </>
                  ) : p.price === null || p.price === undefined ? (
                    <span className="text-muted">—</span>
                  ) : (
                    money(p.price, p.currency, currency)
                  )}
                </div>
              )
            },
          },
          {
            key: "stock",
            header: "Stock",
            sortable: true,
            hideOnMobile: true,
            cell: (p) =>
              p.stock === null || p.stock === undefined ? (
                p.availability === "out_of_stock" ? <Badge tone="danger">Out of stock</Badge> : <span className="text-muted">Not tracked</span>
              ) : p.stock <= 0 ? (
                <Badge tone="danger">Out of stock</Badge>
              ) : (
                <span className="tabular-nums">{formatNumber(p.stock)}</span>
              ),
          },
          { key: "whatsapp", header: "WhatsApp catalog", hideOnMobile: true, cell: (p) => <SyncBadge p={p} /> },
          { key: "is_active", header: "Status", cell: (p) => <StatusBadge status={p.is_active === false ? "inactive" : "active"} /> },
        ]}
      />
    </>
  )
}
