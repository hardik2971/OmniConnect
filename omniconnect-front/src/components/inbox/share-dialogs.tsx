"use client"

/* eslint-disable @next/next/no-img-element */
import { useState } from "react"
import { useQuery } from "@tanstack/react-query"
import Link from "next/link"
import { Check, ClipboardList, CornerDownLeft, Package, Plus, Search, TicketPercent } from "lucide-react"
import { catalogApi, discountsApi, productsApi } from "@/api/commerce.api"
import { whatsappFlowsApi } from "@/api/automations.api"
import { conversationsApi } from "@/api/inbox.api"
import { discountLabel, isOutOfStock, money, salePrice, useStoreCurrency } from "@/components/commerce/commerce-shared"
import { DiscountForm, DiscountStoreBadges } from "@/components/commerce/discount-form"
import { Button } from "@/components/ui/button"
import { Dialog } from "@/components/ui/dialog"
import { Field, Input, Textarea } from "@/components/ui/input"
import { Skeleton, SkeletonRows } from "@/components/ui/skeleton"
import { Tabs } from "@/components/ui/tabs"
import { EmptyState, ErrorState } from "@/components/shared/states"
import { useDebounce } from "@/hooks/use-debounce"
import { useMutate } from "@/hooks/use-mutate"
import { cn, formatDate } from "@/lib/utils"
import type { DiscountCode, Message, Product } from "@/types/models"
import { T, useT } from "@/lib/i18n"

interface Props {
  conversationId: string
  onClose: () => void
  /** Called with the stored message; it may have status "failed". */
  onSent: (m: Message) => void
}

const row = (on: boolean) => cn("flex w-full items-center gap-3 rounded-lg border px-3 py-2 text-left transition-colors", on ? "border-primary bg-primary-soft/50" : "border-transparent hover:bg-surface-2")

/** Product search with an in-stock filter. `synced` shows only products in the WhatsApp catalog as choosable. */
function ProductPicker({ picked, onToggle, synced }: { picked: string[]; onToggle: (p: Product) => void; synced?: boolean }) {
  const currency = useStoreCurrency()
  const [search, setSearch] = useState("")
  const [stock, setStock] = useState<"all" | "in_stock">("all")
  const t = useT()
  const term = useDebounce(search, 300)
  const params = { per_page: 50, search: term || undefined, is_active: "1", inventory: stock === "in_stock" ? stock : undefined }
  const q = useQuery({ queryKey: ["products", "share", params], queryFn: () => productsApi.list(params) })
  const items = q.data?.items ?? []
  return (
    <>
      <div className="flex flex-col gap-2 sm:flex-row sm:items-center">
        <div className="flex-1">
          <Input icon={<Search />} value={search} onChange={(e) => setSearch(e.target.value)} placeholder="Search by name or SKU" aria-label="Search products" />
        </div>
        <Tabs size="sm" value={stock} onChange={setStock} items={[{ value: "all", label: "All" }, { value: "in_stock", label: "In stock" }]} />
      </div>
      <div className="scrollbar-thin max-h-72 space-y-1 overflow-y-auto">
        {q.isLoading ? (
          <SkeletonRows rows={4} />
        ) : q.error ? (
          <ErrorState error={q.error} onRetry={() => q.refetch()} />
        ) : items.length === 0 ? (
          <EmptyState compact title={term || stock === "in_stock" ? "No products match" : "No products yet"} description={term || stock === "in_stock" ? undefined : "Add products under Commerce, Catalog."} />
        ) : (
          items.map((p) => {
            const on = picked.includes(p.id)
            const missing = synced && !p.meta_synced_at
            return (
              <button key={p.id} type="button" aria-pressed={on} disabled={missing} onClick={() => onToggle(p)} className={cn(row(on), "disabled:cursor-not-allowed disabled:opacity-55")}>
                <span className="relative flex size-10 shrink-0 items-center justify-center overflow-hidden rounded-lg bg-surface-2 text-muted">
                  {p.image_url ? <img src={p.image_url} alt="" className="size-full object-cover" /> : <Package className="size-4" />}
                  {on && synced && (
                    <span className="absolute inset-0 flex items-center justify-center bg-primary/80 text-primary-fg">
                      <Check className="size-4" />
                    </span>
                  )}
                </span>
                <span className="min-w-0 flex-1">
                  <span className="block truncate text-sm font-medium">{p.name}</span>
                  <span className="block truncate text-xs text-muted">
                    {missing ? t("Not in your WhatsApp catalog yet") : [isOutOfStock(p) ? t("Out of stock") : typeof p.stock === "number" && t("{n} in stock", { n: p.stock }), p.sku].filter(Boolean).join(" · ")}
                  </span>
                </span>
                <span className="text-right text-sm tabular-nums">
                  {money(salePrice(p) ?? p.price, p.currency, currency)}
                  {salePrice(p) !== null && <span className="block text-xs text-muted line-through">{money(p.price, p.currency, currency)}</span>}
                </span>
              </button>
            )
          })
        )}
      </div>
    </>
  )
}

export function SendProductDialog({ conversationId, onClose, onSent, onInsert }: Props & { onInsert: (text: string) => void }) {
  const currency = useStoreCurrency()
  const [product, setProduct] = useState<Product | null>(null)
  const picked = product?.id ?? ""
  const [note, setNote] = useState("")
  const send = useMutate(() => conversationsApi.sendProduct(conversationId, { product_id: picked, note: note.trim() || undefined }), { onSuccess: onSent })
  return (
    <Dialog
      open
      onClose={onClose}
      title="Send a product"
      description="The customer gets its picture, price and description."
      footer={
        <>
          <Button variant="ghost" onClick={onClose}>
            Cancel
          </Button>
          <Button
            variant="outline"
            disabled={!product}
            onClick={() => product && onInsert([`${product.name}, ${money(salePrice(product) ?? product.price, product.currency, currency)}`, product.product_url].filter(Boolean).join("\n"))}
          >
            <CornerDownLeft /> Put in reply
          </Button>
          <Button disabled={!picked} loading={send.isPending} onClick={() => send.mutate(undefined)}>
            Send product
          </Button>
        </>
      }
    >
      <div className="space-y-3">
        <ProductPicker picked={picked ? [picked] : []} onToggle={setProduct} />
        <Field label="Note" hint="Optional. Sent with the product.">
          <Input value={note} maxLength={500} onChange={(e) => setNote(e.target.value)} placeholder="This is the one we talked about" aria-label="Note" />
        </Field>
      </div>
    </Dialog>
  )
}

/** WhatsApp shows at most this many products in one list. */
const MAX_LIST = 30

export function SendCatalogDialog({ conversationId, onClose, onSent }: Props) {
  const catalog = useQuery({ queryKey: ["catalog"], queryFn: catalogApi.get })
  const [mode, setMode] = useState<"all" | "some">("all")
  const [ids, setIds] = useState<string[]>([])
  const [body, setBody] = useState("Here's our catalog. Tap to browse and order right here.")
  const [footer, setFooter] = useState("")
  const t = useT()
  const connected = !!catalog.data?.connected
  const send = useMutate(
    () => conversationsApi.sendCatalog(conversationId, { body: body.trim(), footer: footer.trim() || undefined, product_ids: mode === "some" ? ids : undefined }),
    { onSuccess: onSent },
  )
  return (
    <Dialog
      open
      onClose={onClose}
      title="Send the WhatsApp catalog"
      description="The customer browses and orders without leaving the chat."
      footer={
        <>
          <Button variant="ghost" onClick={onClose}>
            Cancel
          </Button>
          <Button disabled={!connected || !body.trim() || (mode === "some" && !ids.length)} loading={send.isPending} onClick={() => send.mutate(undefined)}>
            Send catalog
          </Button>
        </>
      }
    >
      {catalog.isLoading ? (
        <Skeleton className="h-40" />
      ) : catalog.error ? (
        <ErrorState error={catalog.error} onRetry={() => catalog.refetch()} />
      ) : !connected ? (
        <EmptyState
          compact
          icon={<Package />}
          title="No WhatsApp catalog connected"
          description={
            <>
              <T>Connect it under</T>{" "}
              <Link href="/commerce/catalog" className="font-medium text-primary hover:underline">
                <T>Commerce, Catalog</T>
              </Link>{" "}
              <T>first.</T>
            </>
          }
        />
      ) : (
        <div className="space-y-4">
          <Tabs value={mode} onChange={setMode} items={[{ value: "all", label: "Whole catalog" }, { value: "some", label: "Chosen products", count: ids.length || undefined }]} />
          {mode === "some" && (
            <div className="space-y-2">
              <ProductPicker synced picked={ids} onToggle={(p) => setIds((v) => (v.includes(p.id) ? v.filter((x) => x !== p.id) : v.length < MAX_LIST ? [...v, p.id] : v))} />
              {ids.length === MAX_LIST && <p className="text-xs text-muted">{t("WhatsApp shows up to {n} products in one message.", { n: MAX_LIST })}</p>}
            </div>
          )}
          <Field label="Message" htmlFor="catalog-body" required>
            <Textarea id="catalog-body" value={body} maxLength={1024} onChange={(e) => setBody(e.target.value)} className="min-h-[72px]" />
          </Field>
          <Field label="Small print" htmlFor="catalog-footer" hint="Optional. Shown in grey under the message.">
            <Input id="catalog-footer" value={footer} maxLength={60} onChange={(e) => setFooter(e.target.value)} />
          </Field>
        </div>
      )}
    </Dialog>
  )
}

export function SendDiscountDialog({ conversationId, onClose, onSent, onInsert }: Props & { onInsert: (text: string) => void }) {
  const [creating, setCreating] = useState(false)
  const [picked, setPicked] = useState<DiscountCode | null>(null)
  const [note, setNote] = useState("")
  const t = useT()
  const q = useQuery({ queryKey: ["discount-codes", "active"], queryFn: () => discountsApi.list({ state: "active", per_page: 50 }) })
  const send = useMutate(() => conversationsApi.sendDiscount(conversationId, { discount_code_id: picked!.id, note: note.trim() || undefined }), { onSuccess: onSent })
  const items = q.data?.items ?? []
  if (creating)
    return (
      <Dialog open onClose={onClose} title="New discount code" description="You can send it to this customer next.">
        <DiscountForm
          compact
          onCancel={() => setCreating(false)}
          onCreated={(d) => {
            setPicked(d)
            setCreating(false)
          }}
        />
      </Dialog>
    )
  return (
    <Dialog
      open
      onClose={onClose}
      title="Send a discount code"
      description="It comes off the customer's next WhatsApp order by itself."
      footer={
        <>
          <Button variant="ghost" onClick={onClose}>
            Cancel
          </Button>
          <Button variant="outline" disabled={!picked} onClick={() => picked && onInsert(`${discountLabel(picked)} with the code ${picked.code}`)}>
            <CornerDownLeft /> Put in reply
          </Button>
          <Button disabled={!picked} loading={send.isPending} onClick={() => send.mutate(undefined)}>
            Send code
          </Button>
        </>
      }
    >
      <div className="space-y-3">
        <Button variant="outline" size="sm" onClick={() => setCreating(true)}>
          <Plus /> New code
        </Button>
        <div className="scrollbar-thin max-h-72 space-y-1 overflow-y-auto">
          {q.isLoading ? (
            <SkeletonRows rows={3} />
          ) : q.error ? (
            <ErrorState error={q.error} onRetry={() => q.refetch()} />
          ) : items.length === 0 ? (
            <EmptyState compact icon={<TicketPercent />} title="No active codes" description="Make one to send it here." />
          ) : (
            items.map((d) => (
              <button key={d.id} type="button" aria-pressed={picked?.id === d.id} onClick={() => setPicked(d)} className={row(picked?.id === d.id)}>
                <span className="min-w-0 flex-1">
                  <span className="block truncate text-sm font-medium">{d.code}</span>
                  <span className="block text-xs text-muted">{d.expires_at ? t("Until {date}", { date: formatDate(d.expires_at, true) }) : t("No end date")}</span>
                  <span className="mt-1 flex flex-wrap gap-1 empty:hidden">
                    <DiscountStoreBadges d={d} />
                  </span>
                </span>
                <span className="text-sm tabular-nums">{discountLabel(d)}</span>
              </button>
            ))
          )}
        </div>
        <Field label="Note" htmlFor="discount-note" hint="Optional. Sent above the code.">
          <Input id="discount-note" value={note} maxLength={500} onChange={(e) => setNote(e.target.value)} placeholder="A little thank you" />
        </Field>
      </div>
    </Dialog>
  )
}

export function SendFormDialog({ conversationId, onClose, onSent }: Props) {
  const [picked, setPicked] = useState("")
  const [body, setBody] = useState("Please fill in this short form.")
  const [button, setButton] = useState("Open form")
  const t = useT()
  const q = useQuery({ queryKey: ["whatsapp-flows", "published"], queryFn: whatsappFlowsApi.published })
  const send = useMutate(() => conversationsApi.sendForm(conversationId, { whatsapp_flow_id: picked, body: body.trim(), button_text: button.trim() || undefined }), { onSuccess: onSent })
  return (
    <Dialog
      open
      onClose={onClose}
      title="Send a form"
      description="Opens inside WhatsApp. The answers come back to this chat."
      footer={
        <>
          <Button variant="ghost" onClick={onClose}>
            Cancel
          </Button>
          <Button disabled={!picked || !body.trim()} loading={send.isPending} onClick={() => send.mutate(undefined)}>
            Send form
          </Button>
        </>
      }
    >
      <div className="space-y-3">
        <div className="scrollbar-thin max-h-56 space-y-1 overflow-y-auto">
          {q.isLoading ? (
            <SkeletonRows rows={3} />
          ) : q.error ? (
            <ErrorState error={q.error} onRetry={() => q.refetch()} />
          ) : !q.data?.length ? (
            <EmptyState compact title="No published forms" description="Publish one under Automations, WhatsApp Flows." />
          ) : (
            q.data.map((f) => (
              <button key={f.id} type="button" aria-pressed={picked === f.id} onClick={() => setPicked(f.id)} className={row(picked === f.id)}>
                <ClipboardList className="size-4 text-accent" />
                <span className="truncate text-sm font-medium">{f.name}</span>
              </button>
            ))
          )}
        </div>
        <Field label="Message" required>
          <Textarea value={body} maxLength={1024} onChange={(e) => setBody(e.target.value)} aria-label={t("Form message")} />
        </Field>
        <Field label="Button">
          <Input value={button} maxLength={30} onChange={(e) => setButton(e.target.value)} aria-label="Button text" />
        </Field>
      </div>
    </Dialog>
  )
}
