import type { Metadata } from "next"
import { BillingDetailsView } from "@/components/billing/details-view"

export const metadata: Metadata = { title: "Billing details" }

export default function Page() {
  return <BillingDetailsView />
}
