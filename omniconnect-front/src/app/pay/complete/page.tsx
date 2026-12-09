import { Suspense } from "react"
import type { Metadata } from "next"
import { PaymentCompleteView } from "@/components/commerce/payment-complete-view"

export const metadata: Metadata = { title: "Payment status", robots: { index: false, follow: false } }

/** Public buyer receipt: Creem's success redirect and Razorpay's payment-link callback land here. */
export default function Page() {
  return (
    <main className="flex min-h-dvh items-center justify-center bg-surface-2/40 px-5 py-12">
      <Suspense>
        <PaymentCompleteView />
      </Suspense>
    </main>
  )
}
