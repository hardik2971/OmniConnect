import type { Metadata } from "next"
import { OrderAutomationsView } from "@/components/commerce/order-automations-view"

export const metadata: Metadata = { title: "Order automations" }

export default function Page() {
  return <OrderAutomationsView />
}
