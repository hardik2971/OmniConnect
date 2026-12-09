"use client"

import { usePathname, useSearchParams } from "next/navigation"
import { useQuery } from "@tanstack/react-query"
import { Tabs } from "@/components/ui/tabs"
import { PAYMENT_ITEMS } from "@/components/commerce/commerce-nav"
import { paymentConnectionApi, type PaymentProvider } from "@/api/commerce.api"

export const PROVIDERS: { value: PaymentProvider; label: string }[] = [
  { value: "razorpay", label: "Razorpay" },
  { value: "creem", label: "Creem" },
]

export function useProvider(): PaymentProvider {
  const p = useSearchParams().get("provider")
  return p === "creem" ? "creem" : "razorpay"
}

export function usePaymentConnection(provider: PaymentProvider) {
  return useQuery({ queryKey: ["payment-connection", provider], queryFn: paymentConnectionApi(provider).status })
}

/** The currency a provider collects in: Razorpay is INR-only, Creem uses the account's chosen currency. */
export function providerCurrency(provider: PaymentProvider, connectionCurrency?: string | null): string {
  return provider === "razorpay" ? "INR" : (connectionCurrency || "USD").toUpperCase()
}

/** Provider tabs + payment sub-pages; the provider rides along in the query string. */
export function PaymentsToolbar() {
  const pathname = usePathname()
  const provider = useProvider()
  const active = [...PAYMENT_ITEMS].sort((a, b) => b.href.length - a.href.length).find((i) => pathname === i.href || pathname.startsWith(i.href + "/"))
  return (
    <div className="mb-6 flex flex-col gap-3 md:flex-row md:items-center md:justify-between">
      <Tabs
        value={active?.href ?? PAYMENT_ITEMS[0].href}
        items={PAYMENT_ITEMS.map((i) => ({ value: i.href, label: i.label, href: `${i.href}?provider=${provider}` }))}
      />
      <Tabs<PaymentProvider>
        size="sm"
        value={provider}
        items={PROVIDERS.map((p) => ({ value: p.value, label: p.label, href: `${pathname}?provider=${p.value}` }))}
      />
    </div>
  )
}
