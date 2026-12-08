"use client"

import { usePathname, useSearchParams } from "next/navigation"
import { Tabs } from "@/components/ui/tabs"
import { SubNav } from "@/components/shared/sub-nav"
import { PAYMENT_ITEMS } from "@/components/commerce/commerce-nav"
import type { PaymentProvider } from "@/api/commerce.api"

export const PROVIDERS: { value: PaymentProvider; label: string }[] = [
  { value: "razorpay", label: "Razorpay" },
  { value: "creem", label: "Creem" },
]

export function useProvider(): PaymentProvider {
  const p = useSearchParams().get("provider")
  return p === "creem" ? "creem" : "razorpay"
}

/** Provider tabs + payment sub-pages; the provider rides along in the query string. */
export function PaymentsToolbar() {
  const pathname = usePathname()
  const provider = useProvider()
  return (
    <div className="mb-6 flex flex-col gap-3 md:flex-row md:items-center md:justify-between">
      <SubNav items={PAYMENT_ITEMS.map((i) => ({ ...i, href: i.href }))} />
      <Tabs<PaymentProvider>
        size="sm"
        value={provider}
        items={PROVIDERS.map((p) => ({ value: p.value, label: p.label, href: `${pathname}?provider=${p.value}` }))}
      />
    </div>
  )
}
