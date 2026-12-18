"use client"

/* eslint-disable @next/next/no-img-element */
import { useMemo, useState } from "react"
import { useQuery } from "@tanstack/react-query"
import { ExternalLink, LayoutGrid, Link2, List, Package, RefreshCw, Unplug, UploadCloud } from "lucide-react"
import { toast } from "sonner"
import { Badge, StatusBadge } from "@/components/ui/badge"
import { Button } from "@/components/ui/button"
import { Card, CardBody, CardHeader } from "@/components/ui/card"
import { Dialog } from "@/components/ui/dialog"
import { Field, Input, Select } from "@/components/ui/input"
import { Skeleton } from "@/components/ui/skeleton"
import { CrudSection } from "@/components/shared/crud-page"
import { PageHeader } from "@/components/shared/page-header"
import { ErrorState } from "@/components/shared/states"
import { confirm } from "@/components/shared/confirm"
import type { FieldDef } from "@/components/shared/resource-form"
import { CommerceNav } from "@/components/commerce/commerce-nav"
import { CURRENCY_OPTIONS, isOutOfStock, money, salePrice, useStoreCurrency } from "@/components/commerce/commerce-shared"
import { catalogApi, productsApi, shopifyApi, wooApi, type CatalogSyncResult } from "@/api/commerce.api"
import { useMutate } from "@/hooks/use-mutate"
import { cn, formatDate, formatNumber } from "@/lib/utils"
import { T, translate, useT, type Translate } from "@/lib/i18n"
import { canAccess } from "@/lib/rbac"
import { useRoles } from "@/store/auth-store"
import type { Product } from "@/types/models"

/** Same limit as the API's `inventory=low_stock` filter. */
const LOW_STOCK = 5

function productFields(currency: string, t: Translate): FieldDef[] {
  return [
    { name: "name", label: "Product name", required: true, full: true },
    { name: "price", label: "Price", type: "number", required: true, min: 0.01 },
    { name: "sale_price", label: "Sale price", type: "number", min: 0, hint: "Optional. What customers pay instead of the price." },
    { name: "currency", label: "Currency", type: "select", options: CURRENCY_OPTIONS, defaultValue: currency, placeholder: t("Store currency ({currency})", { currency }) },
    { name: "stock", label: "Stock", type: "number", min: 0, hint: "Leave empty if you don't track stock." },
    { name: "sku", label: "SKU" },
    { name: "retailer_id", label: "Catalog content ID", hint: "The item's ID in your WhatsApp catalog. Leave empty to use the SKU." },
    { name: "image_url", label: "Image URL", type: "url", full: true, hint: "Needed to show the product in your WhatsApp catalog." },
    { name: "product_url", label: "Product page", type: "url", full: true, hint: "Optional. A link to the product in your online store." },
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
    product_url: p.product_url ?? "",
    description: p.description ?? "",
    is_active: p.is_active !== false,
  }
}

function syncToast(r: CatalogSyncResult) {
  if (r.failed === 0) toast.success(r.synced === 1 ? translate("Synced 1 product to your WhatsApp catalog") : translate("Synced {n} products to your WhatsApp catalog", { n: r.synced }))
  else toast.warning(translate("Synced {synced}. {failed} need attention: {reason}", { synced: r.synced, failed: r.failed, reason: Object.values(r.errors)[0] ?? translate("see the WhatsApp column") }))
}

function MetaCatalogCard() {
  const t = useT()
  const q = useQuery({ queryKey: ["catalog"], queryFn: catalogApi.get })
  const sets = useQuery({ queryKey: ["catalog", "sets"], queryFn: catalogApi.sets, enabled: !!q.data?.connected })
  const [catalogId, setCatalogId] = useState("")
  const canManage = canAccess(useRoles(), "settings") // connecting the catalog is administrator-only
  const connect = useMutate((id: string) => catalogApi.connect({ catalog_id: id }), { success: "Catalog connected", invalidate: [["catalog"], ["checkout", "storefront"]] })
  const disconnect = useMutate(() => catalogApi.disconnect(), { success: "Catalog disconnected", invalidate: [["catalog"], ["checkout", "storefront"]] })
  const available = Array.isArray(q.data?.available) ? q.data.available : []
  const setRows = Array.isArray(sets.data) ? sets.data : []

  return (
    <Card className="mb-6">
      <CardHeader
        title="WhatsApp catalog"
        description="Connect your Meta commerce catalog so customers can browse and order inside WhatsApp."
        action={q.data?.connected ? <Badge tone="success" dot>{t("Connected")}</Badge> : <Badge>{t("Not connected")}</Badge>}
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
                <p className="text-sm font-medium">{q.data.catalog_name ?? t("Meta catalog")}</p>
                <p className="text-xs text-muted">
                  {t("Catalog ID")} {q.data.catalog_id}
                  {q.data.connected_at && ` · ${t("connected {date}", { date: formatDate(q.data.connected_at) })}`}
                </p>
              </div>
              {canManage && (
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
              )}
            </div>
            <div>
              <p className="mb-2 text-[13px] font-medium text-muted">{t("Product sets")}</p>
              {sets.isLoading ? (
                <Skeleton className="h-8 w-1/2" />
              ) : sets.error ? (
                <p className="text-sm text-muted">{t("Product sets couldn't be loaded from Meta.")}</p>
              ) : setRows.length === 0 ? (
                <p className="text-sm text-muted">{t("This catalog has no product sets yet.")}</p>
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
        ) : !canManage ? (
          <p className="text-sm text-muted">{t("Ask an administrator to connect your WhatsApp catalog.")}</p>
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
                      {typeof c.product_count === "number" ? ` (${t("{n} products", { n: formatNumber(c.product_count) })})` : ""}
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
        <Badge tone="warning" dot><T>Needs attention</T></Badge>
      </span>
    )
  if (p.meta_synced_at)
    return (
      <span title={translate("Synced {date}", { date: formatDate(p.meta_synced_at, true) })}>
        <Badge tone="success" dot><T>Synced</T></Badge>
      </span>
    )
  return <Badge><T>Not synced</T></Badge>
}

function Price({ p, currency }: { p: Product; currency: string }) {
  const sale = salePrice(p)
  if (sale !== null)
    return (
      <>
        <span className="font-medium">{money(sale, p.currency, currency)}</span> <span className="text-xs text-muted line-through">{money(p.price, p.currency, currency)}</span>
      </>
    )
  return p.price === null || p.price === undefined ? <span className="text-muted"><T>No price</T></span> : <>{money(p.price, p.currency, currency)}</>
}

function StockLabel({ p }: { p: Product }) {
  if (isOutOfStock(p)) return <Badge tone="danger"><T>Out of stock</T></Badge>
  if (p.stock === null || p.stock === undefined) return <span className="text-muted"><T>Not tracked</T></span>
  return (
    <span className="flex items-center gap-2 tabular-nums">
      {formatNumber(p.stock)} {p.stock <= LOW_STOCK && <Badge tone="warning"><T>Low</T></Badge>}
    </span>
  )
}

function ProductCard({ p, currency, actions, onOpen }: { p: Product; currency: string; actions: React.ReactNode; onOpen: () => void }) {
  const t = useT()
  const low = !isOutOfStock(p) && typeof p.stock === "number" && p.stock <= LOW_STOCK
  return (
    <div className="group relative flex h-full flex-col overflow-hidden rounded-xl border border-border bg-surface transition-shadow focus-within:shadow-lift hover:shadow-lift">
      <div className="relative flex aspect-square items-center justify-center overflow-hidden bg-surface-2 text-muted">
        {p.image_url ? <img src={p.image_url} alt="" loading="lazy" className="size-full object-cover" /> : <Package className="size-8" />}
        {(p.is_active === false || isOutOfStock(p) || low) && (
          <span className="absolute left-2 top-2">
            {p.is_active === false ? <Badge className="bg-surface">{t("Hidden")}</Badge> : isOutOfStock(p) ? <Badge tone="danger">{t("Out of stock")}</Badge> : <Badge tone="warning">{t("{n} left", { n: p.stock ?? 0 })}</Badge>}
          </span>
        )}
      </div>
      <div className="flex flex-1 items-start gap-1 p-3 pr-1.5">
        <div className="min-w-0 flex-1">
          {/* The button covers the card; the menu sits above it. */}
          <button type="button" onClick={onOpen} className="line-clamp-2 text-left text-sm font-medium outline-none after:absolute after:inset-0 after:rounded-xl focus-visible:after:ring-2 focus-visible:after:ring-primary">
            {p.name}
          </button>
          <p className="mt-1 text-sm tabular-nums">
            <Price p={p} currency={currency} />
          </p>
          {p.sku && <p className="mt-0.5 truncate text-xs text-muted">{t("SKU")} {p.sku}</p>}
        </div>
        <div className="relative z-[1]">{actions}</div>
      </div>
    </div>
  )
}

const STORE_NAMES: Record<string, string> = { woocommerce: "WooCommerce", shopify: "Shopify" }

export function CatalogView() {
  const t = useT()
  const currency = useStoreCurrency()
  const fields = useMemo(() => productFields(currency, t), [currency, t])
  const [inventory, setInventory] = useState("")
  const [source, setSource] = useState("")
  const [grid, setGrid] = useState(false)
  const woo = useQuery({ queryKey: ["woocommerce", "status"], queryFn: wooApi.status, staleTime: 60_000 })
  const shopify = useQuery({ queryKey: ["shopify", "status"], queryFn: shopifyApi.status, staleTime: 60_000 })
  const stores = [...(woo.data?.connected ? ["woocommerce"] : []), ...(shopify.data?.connected ? ["shopify"] : [])]
  // Products copied from a connected store are changed there.
  const fromStore = (p: Product) => stores.includes(p.source ?? "")
  const [details, setDetails] = useState<Product | null>(null)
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
        editFields={(p) =>
          fromStore(p)
            ? fields
                .filter((f) => f.name === "retailer_id" || f.name === "is_active")
                .map((f) => (f.name === "is_active" ? { ...f, hint: "Name, price and stock come from your store. Change them there.", full: true } : { ...f, full: true }))
            : fields
        }
        canDelete={(p) => !fromStore(p)}
        card={grid ? (p, actions) => <ProductCard p={p} currency={currency} actions={actions} onOpen={() => setDetails(p)} /> : undefined}
        filters={{ inventory: inventory || undefined, source: source || undefined }}
        onRowClick={setDetails}
        toolbar={
          <>
            <div className="flex rounded-lg bg-surface-2 p-0.5" role="group" aria-label={t("View")}>
              {([false, true] as const).map((v) => (
                <button
                  key={String(v)}
                  type="button"
                  aria-label={v ? t("Grid view") : t("List view")}
                  aria-pressed={grid === v}
                  onClick={() => setGrid(v)}
                  className={cn("flex size-8 items-center justify-center rounded-md transition-colors [&_svg]:size-4", grid === v ? "bg-surface text-fg shadow-soft" : "text-muted hover:text-fg")}
                >
                  {v ? <LayoutGrid /> : <List />}
                </button>
              ))}
            </div>
            {stores.length > 0 && (
              <Select aria-label={t("Where from")} value={source} onChange={(e) => setSource(e.target.value)} className="h-9 w-40">
                <option value="">All products</option>
                {stores.map((s) => (
                  <option key={s} value={s}>
                    {t("From {store}", { store: STORE_NAMES[s] })}
                  </option>
                ))}
              </Select>
            )}
            <Select aria-label={t("Stock")} value={inventory} onChange={(e) => setInventory(e.target.value)} className="h-9 w-36">
              <option value="">Any stock</option>
              <option value="in_stock">In stock</option>
              <option value="low_stock">Low stock</option>
              <option value="out_of_stock">Out of stock</option>
              <option value="untracked">Not tracked</option>
            </Select>
            <Button
              size="sm"
              variant="outline"
              disabled={!connected}
              title={connected ? undefined : t("Connect your WhatsApp catalog first")}
              loading={syncAll.isPending}
              onClick={() => syncAll.mutate()}
            >
              <UploadCloud /> Sync to WhatsApp
            </Button>
          </>
        }
        rowActions={(p) => [{ label: "Sync to WhatsApp", icon: <RefreshCw />, onSelect: () => syncOne.mutate(p.id), hidden: !connected }]}
        empty={inventory ? { title: "No products match", description: "No product has this stock status." } : { title: "No products yet", description: "Add products to send them in chats, chatbots and campaigns." }}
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
                  {(p.sku || STORE_NAMES[p.source ?? ""]) && (
                    <p className="truncate text-xs text-muted">{[p.sku && `${t("SKU")} ${p.sku}`, STORE_NAMES[p.source ?? ""]].filter(Boolean).join(" · ")}</p>
                  )}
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
                <Price p={p} currency={currency} />
              </div>
            ),
          },
          {
            key: "stock",
            header: "Stock",
            sortable: true,
            hideOnMobile: true,
            cell: (p) => <StockLabel p={p} />,
          },
          { key: "whatsapp", header: "WhatsApp catalog", hideOnMobile: true, cell: (p) => <SyncBadge p={p} /> },
          { key: "is_active", header: "Status", cell: (p) => <StatusBadge status={p.is_active === false ? "inactive" : "active"} /> },
        ]}
      />
      <Dialog open={!!details} onClose={() => setDetails(null)} title={details?.name ?? ""} description={details?.sku ? `${t("SKU")} ${details.sku}` : undefined}>
        {details && (
          <div className="space-y-4">
            {details.image_url && <img src={details.image_url} alt={details.name} className="max-h-72 w-full rounded-lg bg-surface-2 object-contain" />}
            <dl className="grid grid-cols-[130px_1fr] gap-y-2.5 text-sm">
              <dt className="text-muted">{t("Price")}</dt>
              <dd className="tabular-nums">{details.price === null ? "—" : money(details.price, details.currency, currency)}</dd>
              {Number(details.sale_price) > 0 && (
                <>
                  <dt className="text-muted">{t("Sale price")}</dt>
                  <dd className="tabular-nums">{money(details.sale_price, details.currency, currency)}</dd>
                </>
              )}
              <dt className="text-muted">{t("Stock")}</dt>
              <dd>{isOutOfStock(details) ? t("Out of stock") : (details.stock ?? t("Not tracked"))}</dd>
              <dt className="text-muted">{t("Comes from")}</dt>
              <dd>{STORE_NAMES[details.source ?? ""] ?? t("Added here")}</dd>
              <dt className="text-muted">{t("Catalog content ID")}</dt>
              <dd className="break-all">{details.retailer_id ?? "—"}</dd>
              <dt className="text-muted">{t("WhatsApp catalog")}</dt>
              <dd>
                <SyncBadge p={details} />
                {details.meta_sync_error && <p className="mt-1 text-xs text-danger">{details.meta_sync_error}</p>}
              </dd>
              <dt className="text-muted">{t("Added")}</dt>
              <dd>{formatDate(details.created_at)}</dd>
            </dl>
            {details.description && <p className="whitespace-pre-wrap text-sm">{details.description}</p>}
            {details.product_url && (
              <a href={details.product_url} target="_blank" rel="noreferrer" className="inline-flex items-center gap-1.5 text-sm font-medium text-primary hover:underline">
                <ExternalLink className="size-3.5" /> {t("Open product page")}
              </a>
            )}
          </div>
        )}
      </Dialog>
    </>
  )
}
