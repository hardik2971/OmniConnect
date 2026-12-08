import { Suspense } from "react"
import type { Metadata } from "next"
import { PaymentsOverviewView } from "@/components/commerce/payments-overview-view"

export const metadata: Metadata = { title: "Payments" }

export default function Page() {
  return (
    <Suspense>
      <PaymentsOverviewView />
    </Suspense>
  )
}
