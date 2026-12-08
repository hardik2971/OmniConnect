import { Suspense } from "react"
import type { Metadata } from "next"
import { PaymentRequestsView } from "@/components/commerce/payment-requests-view"

export const metadata: Metadata = { title: "Payment links" }

export default function Page() {
  return (
    <Suspense>
      <PaymentRequestsView type="link" />
    </Suspense>
  )
}
