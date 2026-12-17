import type { Metadata } from "next"
import { AllOrdersView } from "@/components/commerce/all-orders-view"

export const metadata: Metadata = { title: "All orders" }

export default function Page() {
  return <AllOrdersView />
}
