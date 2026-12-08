"use client"

import { SubNav } from "@/components/shared/sub-nav"

export function BillingNav() {
  return (
    <SubNav
      className="mb-6"
      items={[
        { label: "Your plan", href: "/billing/your-plan" },
        { label: "Switch plan", href: "/billing/switch-plan" },
        { label: "Billing details", href: "/billing/details" },
        { label: "Charges", href: "/billing/charges" },
      ]}
    />
  )
}
