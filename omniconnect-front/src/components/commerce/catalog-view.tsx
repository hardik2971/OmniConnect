"use client"

/* eslint-disable @next/next/no-img-element */
import { useState } from "react"
import { useQuery } from "@tanstack/react-query"
import { Link2, Package, Unplug } from "lucide-react"
import { Badge, StatusBadge } from "@/components/ui/badge"
import { Button } from "@/components/ui/button"
import { Card, CardBody, CardHeader } from "@/components/ui/card"
import { Field, Input } from "@/components/ui/input"
import { Skeleton } from "@/components/ui/skeleton"
import { CrudSection } from "@/components/shared/crud-page"
import { PageHeader } from "@/components/shared/page-header"
import { ErrorState } from "@/components/shared/states"
import { confirm } from "@/components/shared/confirm"
import type { FieldDef } from "@/components/shared/resource-form"
import { CommerceNav } from "@/components/commerce/commerce-nav"
import { catalogApi, productsApi } from "@/api/commerce.api"
import { useMutate } from "@/hooks/use-mutate"
import { formatCurrency, formatNumber } from "@/lib/utils"
import type { Product } from "@/types/models"

const FIELDS: FieldDef[] = [
  { name: "name", label: "Product name", required: true, full: true },
  { name: "price", label: "Price", type: "number", required: true, min: 0 },
  { name: "sale_price", label: "Sale price", type: "number", min: 0 },
  { name: "currency", label: "Currency", placeholder: "USD", defaultValue: "USD" },
  { name: "sku", label: "SKU" },
  { name: "stock", label: "Stock", type: "number", min: 0 },
  { name: "retailer_id", label: "Meta retailer ID", hint: "Links this product to an item in your WhatsApp catalog." },
  { name: "image_url", label: "Image URL", type: "url", full: true },
  { name: "description", label: "Description", type: "textarea" },
  { name: "is_active", label: "Visible to customers", type: "switch", defaultValue: true },
]

function MetaCatalogCard() {
  const q = useQuery({ queryKey: ["catalog"], queryFn: catalogApi.get })
  const sets = useQuery({ queryKey: ["catalog", "sets"], queryFn: catalogApi.sets, enabled: !!q.data?.connected })
  const [catalogId, setCatalogId] = useState("")
  const connect = useMutate((id: string) => catalogApi.connect({ catalog_id: id }), {
    success: "Catalog connected",
    invalidate: [["catalog"]],
  })
  const disconnect = useMutate(() => catalogApi.disconnect(), { success: "Catalog disconnected", invalidate: [["catalog"]] })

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
                <p className="text-sm font-medium">{q.data.name ?? "Meta catalog"}</p>
                <p className="text-xs text-muted">Catalog ID {q.data.catalog_id}</p>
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
              ) : (sets.data ?? []).length === 0 ? (
                <p className="text-sm text-muted">This catalog has no product sets yet.</p>
              ) : (
                <div className="flex flex-wrap gap-2">
                  {sets.data!.map((s) => (
                    <Badge key={s.id} tone="primary">
                      {s.name}
                      {s.product_count !== undefined && ` (${formatNumber(s.product_count)})`}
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
            <Field label="Catalog ID" hint="Find it in Meta Commerce Manager under Catalog settings." className="flex-1">
              <Input value={catalogId} onChange={(e) => setCatalogId(e.target.value)} placeholder="e.g. 1234567890" />
            </Field>
            <Button type="submit" loading={connect.isPending} disabled={!catalogId.trim()}>
              <Link2 /> Connect catalog
            </Button>
          </form>
        )}
      </CardBody>
    </Card>
  )
}

export function CatalogView() {
  return (
    <>
      <PageHeader title="Commerce" description="Products, orders and payments that run through WhatsApp." />
      <CommerceNav />
      <MetaCatalogCard />
      <CrudSection<Product>
        queryKey={["products"]}
        api={productsApi}
        entity="Product"
        fields={FIELDS}
        formSize="lg"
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
            cell: (p) => (
              <div className="tabular-nums">
                {p.sale_price ? (
                  <>
                    <span className="font-medium">{formatCurrency(p.sale_price, p.currency)}</span>{" "}
                    <span className="text-xs text-muted line-through">{formatCurrency(p.price, p.currency)}</span>
                  </>
                ) : (
                  formatCurrency(p.price, p.currency)
                )}
              </div>
            ),
          },
          {
            key: "stock",
            header: "Stock",
            hideOnMobile: true,
            cell: (p) =>
              p.stock === null || p.stock === undefined ? (
                <span className="text-muted">Untracked</span>
              ) : p.stock <= 0 ? (
                <Badge tone="danger">Out of stock</Badge>
              ) : (
                <span className="tabular-nums">{formatNumber(p.stock)}</span>
              ),
          },
          { key: "is_active", header: "Status", cell: (p) => <StatusBadge status={p.is_active === false ? "inactive" : "active"} /> },
        ]}
      />
    </>
  )
}
