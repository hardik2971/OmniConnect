"use client"

import { useState } from "react"
import Link from "next/link"
import { useQuery } from "@tanstack/react-query"
import { Badge } from "@/components/ui/badge"
import { Button } from "@/components/ui/button"
import { Field, Input, Select } from "@/components/ui/input"
import { Switch } from "@/components/ui/switch"
import { useStoreCurrency } from "@/components/commerce/commerce-shared"
import { discountsApi, shopifyApi, type DiscountCodeBody } from "@/api/commerce.api"
import { useMutate } from "@/hooks/use-mutate"
import { cn } from "@/lib/utils"
import { T, useT } from "@/lib/i18n"
import type { DiscountCode } from "@/types/models"

const PRESETS = [5, 10, 15, 20, 25, 30]
const VALIDITY = [
  { value: "1", label: "24 hours" },
  { value: "3", label: "3 days" },
  { value: "7", label: "7 days" },
  { value: "30", label: "30 days" },
  { value: "", label: "No end date" },
]

/** Makes a code. `compact` leaves out the limits, for use next to a chat. */
export function DiscountForm({ compact, onCreated, onCancel }: { compact?: boolean; onCreated: (d: DiscountCode) => void; onCancel?: () => void }) {
  const t = useT()
  const currency = useStoreCurrency()
  const [type, setType] = useState<"percent" | "fixed">("percent")
  const [value, setValue] = useState("10")
  const [code, setCode] = useState("")
  const [days, setDays] = useState("7")
  const [min, setMin] = useState("")
  const [max, setMax] = useState("")
  const [once, setOnce] = useState(true)
  const create = useMutate((b: DiscountCodeBody) => discountsApi.create(b), { success: "Discount code created", invalidate: [["discount-codes"]], onSuccess: onCreated })

  const amount = Number(value)
  const valueError = value !== "" && (!(amount > 0) ? "Enter more than 0" : type === "percent" && amount > 100 ? "100% is the most" : null)
  const codeError = code !== "" && !/^[A-Z0-9][A-Z0-9-]{3,31}$/.test(code) ? "Use 4 to 32 letters, numbers or dashes" : null

  return (
    <form
      className="space-y-4"
      onSubmit={(e) => {
        e.preventDefault()
        create.mutate({
          type,
          value: amount,
          code: code || undefined,
          currency: type === "fixed" ? currency : undefined,
          valid_days: days ? Number(days) : null,
          min_order_amount: min ? Number(min) : null,
          max_uses: max ? Number(max) : null,
          once_per_customer: once,
        })
      }}
    >
      <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
        <Field label="Type" htmlFor="discount-type">
          <Select id="discount-type" value={type} onChange={(e) => setType(e.target.value as "percent" | "fixed")}>
            <option value="percent">Percentage</option>
            <option value="fixed">{t("Fixed amount ({currency})", { currency })}</option>
          </Select>
        </Field>
        <Field label={type === "percent" ? "Percent off" : t("Amount off ({currency})", { currency })} htmlFor="discount-value" required error={valueError || undefined}>
          <Input id="discount-value" type="number" min={0} max={type === "percent" ? 100 : undefined} step="any" value={value} onChange={(e) => setValue(e.target.value)} />
        </Field>
      </div>
      {type === "percent" && (
        <div className="flex flex-wrap gap-1.5" role="group" aria-label={t("Common percentages")}>
          {PRESETS.map((p) => (
            <button
              key={p}
              type="button"
              aria-pressed={amount === p}
              onClick={() => setValue(String(p))}
              className={cn("rounded-lg border px-3 py-1.5 text-[13px] font-medium tabular-nums transition-colors pointer-coarse:py-2.5", amount === p ? "border-primary bg-primary-soft text-primary-strong" : "border-border hover:bg-surface-2")}
            >
              {p}%
            </button>
          ))}
        </div>
      )}
      <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
        <Field label="Code" htmlFor="discount-code" hint="Leave empty and we'll make one, like SAVE10-7KQ2." error={codeError ?? undefined}>
          <Input id="discount-code" value={code} maxLength={32} onChange={(e) => setCode(e.target.value.toUpperCase().replace(/\s/g, ""))} placeholder="SUMMER10" className="uppercase placeholder:normal-case" />
        </Field>
        <Field label="Valid for" htmlFor="discount-days">
          <Select id="discount-days" value={days} onChange={(e) => setDays(e.target.value)}>
            {VALIDITY.map((v) => (
              <option key={v.value} value={v.value}>
                {v.label}
              </option>
            ))}
          </Select>
        </Field>
        {!compact && (
          <>
            <Field label={t("Smallest order ({currency})", { currency })} htmlFor="discount-min" hint="Optional.">
              <Input id="discount-min" type="number" min={0} step="any" value={min} onChange={(e) => setMin(e.target.value)} />
            </Field>
            <Field label="Total uses" htmlFor="discount-max" hint="Optional. Leave empty for no limit.">
              <Input id="discount-max" type="number" min={1} step={1} value={max} onChange={(e) => setMax(e.target.value)} />
            </Field>
          </>
        )}
      </div>
      <ShopifyDiscountNote />
      <label className="flex items-center gap-3 text-sm">
        <Switch checked={once} onCheckedChange={setOnce} label={t("Once per customer")} />
        <T>Each customer can use it once</T>
      </label>
      <div className="flex justify-end gap-2">
        {onCancel && (
          <Button type="button" variant="ghost" onClick={onCancel}>
            Cancel
          </Button>
        )}
        <Button type="submit" loading={create.isPending} disabled={!value || !!valueError || !!codeError}>
          Create code
        </Button>
      </div>
    </form>
  )
}

/** Where the code also lives: the connected WooCommerce and Shopify stores, or why it is not there. */
export function DiscountStoreBadges({ d }: { d: DiscountCode }) {
  return (
    <>
      {d.woocommerce_coupon_id && <Badge tone="info"><T>In WooCommerce</T></Badge>}
      {d.store_error && (
        <span title={d.store_error}>
          <Badge tone="warning"><T>Not in WooCommerce</T></Badge>
        </span>
      )}
      {d.shopify_discount_id && <Badge tone="info"><T>In Shopify</T></Badge>}
      {d.shopify_error && (
        <span title={d.shopify_error}>
          <Badge tone="warning"><T>Not in Shopify</T></Badge>
        </span>
      )}
    </>
  )
}

/** Says whether new codes are also added to the Shopify store, or that it has to allow that once. */
function ShopifyDiscountNote() {
  const status = useQuery({ queryKey: ["shopify", "status"], queryFn: shopifyApi.status, staleTime: 60_000 })
  const s = status.data
  if (!s?.connected) return null
  return s.permissions?.discounts ? (
    <p className="text-xs text-muted"><T>The code is also added to your Shopify store.</T></p>
  ) : (
    <p className="text-xs text-warning">
      <T>To add codes to your Shopify store too, reconnect it once and allow discounts.</T>{" "}
      <Link href="/commerce/shopify" className="font-medium underline underline-offset-2">
        <T>Open Shopify store</T>
      </Link>
    </p>
  )
}
