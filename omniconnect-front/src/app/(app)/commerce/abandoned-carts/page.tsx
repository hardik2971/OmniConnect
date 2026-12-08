import type { Metadata } from "next"
import { AbandonedCartsView } from "@/components/commerce/abandoned-carts-view"

export const metadata: Metadata = { title: "Abandoned carts" }

export default function Page() {
  return <AbandonedCartsView />
}
