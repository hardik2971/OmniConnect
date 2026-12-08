import { Suspense } from "react"
import type { Metadata } from "next"
import { PaymentRequestsView } from "@/components/commerce/payment-requests-view"

export const metadata: Metadata = { title: "Payment QR codes" }

export default function Page() {
  return (
    <Suspense>
      <PaymentRequestsView type="qr" />
    </Suspense>
  )
}
