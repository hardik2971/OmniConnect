"use client"

import { useState } from "react"
import { useQuery } from "@tanstack/react-query"
import { Search, UserRound, X } from "lucide-react"
import { Button } from "@/components/ui/button"
import { Input } from "@/components/ui/input"
import { Skeleton } from "@/components/ui/skeleton"
import { checkoutApi } from "@/api/commerce.api"
import { contactsApi } from "@/api/contacts.api"
import { useDebounce } from "@/hooks/use-debounce"
import { cn, formatCurrency } from "@/lib/utils"
import { useT } from "@/lib/i18n"
import type { Contact, DiscountCode, Product } from "@/types/models"

/** Currencies the API accepts for the store and products (`CommerceConstants::CURRENCIES`). */
export const CURRENCIES = [
  "INR", "USD", "EUR", "GBP", "AED", "SAR", "QAR", "KWD", "BHD", "OMR", "SGD", "MYR", "IDR", "THB", "PHP",
  "VND", "JPY", "KRW", "CNY", "HKD", "TWD", "AUD", "NZD", "CAD", "MXN", "BRL", "ARS", "CLP", "COP", "PEN",
  "ZAR", "NGN", "KES", "EGP", "TRY", "ILS", "PKR", "BDT", "LKR", "NPR", "CHF", "SEK", "NOK", "DKK", "PLN",
] as const

export const CURRENCY_OPTIONS = CURRENCIES.map((c) => ({ value: c, label: c }))

/** The business's store currency (Checkout settings; derived from the business until one is saved). */
export function useStoreCurrency(): string {
  const q = useQuery({ queryKey: ["checkout", "settings"], queryFn: checkoutApi.settings, staleTime: 5 * 60_000 })
  return q.data?.currency || "INR"
}

/** Money in the record's own currency, falling back to the store currency. */
export function money(value: number | string | null | undefined, currency: string | null | undefined, fallback: string): string {
  return formatCurrency(Number(value ?? 0), (currency || fallback).toUpperCase())
}

/** The sale price when one is set, else null. */
export function salePrice(p: Product): number | null {
  return Number(p.sale_price ?? 0) > 0 ? Number(p.sale_price) : null
}

export function isOutOfStock(p: Product): boolean {
  return p.availability === "out_of_stock" || (typeof p.stock === "number" && p.stock <= 0)
}

/** "20% off" or "₹500 off". */
/** "20%" or "₹500". */
export function discountValue(d: Pick<DiscountCode, "type" | "value" | "currency">): string {
  return d.type === "percent" ? `${Number(d.value)}%` : formatCurrency(Number(d.value), d.currency ?? "INR")
}

export function discountLabel(d: Pick<DiscountCode, "type" | "value" | "currency">): string {
  return `${discountValue(d)} off`
}

export function discountEnded(d: DiscountCode): boolean {
  return !d.is_active || (!!d.expires_at && new Date(d.expires_at) < new Date())
}

/** The short reference customers see, e.g. #0A9BA072 (same as Order::reference()). */
export function orderRef(id: string): string {
  return `#${id.slice(0, 8).toUpperCase()}`
}

function contactPhone(c: Contact): string | undefined {
  return c.wa_id ? `+${c.wa_id}` : c.phone ? `${c.country_code ? `+${c.country_code} ` : ""}${c.phone}` : c.contact_no
}

/** Search-as-you-type contact chooser. */
export function ContactPicker({
  value,
  onChange,
  invalid,
}: {
  value: Contact | null
  onChange: (c: Contact | null) => void
  invalid?: boolean
}) {
  const t = useT()
  const [term, setTerm] = useState("")
  const search = useDebounce(term, 250)
  const q = useQuery({
    queryKey: ["contacts", "picker", search],
    queryFn: () => contactsApi.list({ search: search || undefined, per_page: 8 }),
    enabled: !value,
  })

  if (value) {
    return (
      <div className="flex h-10 items-center gap-2 rounded-[10px] border border-border bg-surface px-3 text-sm">
        <UserRound className="size-4 text-muted" />
        <span className="min-w-0 flex-1 truncate">
          <span className="font-medium">{value.name}</span>
          {contactPhone(value) && <span className="ml-2 text-muted">{contactPhone(value)}</span>}
        </span>
        <Button variant="ghost" size="icon-sm" aria-label="Change contact" onClick={() => onChange(null)}>
          <X />
        </Button>
      </div>
    )
  }
  const rows = q.data?.items ?? []
  return (
    <div className="space-y-1.5">
      <Input icon={<Search />} value={term} onChange={(e) => setTerm(e.target.value)} placeholder="Search contacts by name or number" aria-invalid={invalid} />
      <div className="max-h-44 overflow-y-auto rounded-[10px] border border-border">
        {q.isLoading ? (
          <div className="space-y-1 p-2">
            <Skeleton className="h-7" />
            <Skeleton className="h-7" />
          </div>
        ) : rows.length === 0 ? (
          <p className="p-3 text-sm text-muted">{search ? t("No contacts match.") : t("No contacts yet.")}</p>
        ) : (
          rows.map((c) => (
            <button
              type="button"
              key={c.id}
              onClick={() => onChange(c)}
              className={cn("flex w-full items-center justify-between gap-3 px-3 py-2 text-left text-sm hover:bg-surface-2")}
            >
              <span className="truncate font-medium">{c.name}</span>
              <span className="shrink-0 text-xs text-muted">{contactPhone(c)}</span>
            </button>
          ))
        )}
      </div>
    </div>
  )
}
