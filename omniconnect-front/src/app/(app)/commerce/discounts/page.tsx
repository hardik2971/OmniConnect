import type { Metadata } from "next"
import { DiscountsView } from "@/components/commerce/discounts-view"

export const metadata: Metadata = { title: "Discounts" }

export default function Page() {
  return <DiscountsView />
}
