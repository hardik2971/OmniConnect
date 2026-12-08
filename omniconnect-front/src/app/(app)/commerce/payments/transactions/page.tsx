import { Suspense } from "react"
import type { Metadata } from "next"
import { TransactionsView } from "@/components/commerce/transactions-view"

export const metadata: Metadata = { title: "Transactions" }

export default function Page() {
  return (
    <Suspense>
      <TransactionsView />
    </Suspense>
  )
}
