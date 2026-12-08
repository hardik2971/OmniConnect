import { Suspense } from "react"
import type { Metadata } from "next"
import { BillingCallbackView } from "@/components/billing/callback-view"

export const metadata: Metadata = { title: "Confirming payment" }

export default function Page() {
  return (
    <Suspense>
      <BillingCallbackView />
    </Suspense>
  )
}
