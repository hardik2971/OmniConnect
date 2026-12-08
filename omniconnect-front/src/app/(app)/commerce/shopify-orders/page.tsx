import type { Metadata } from "next"
import { ShopifyOrdersView } from "@/components/commerce/shopify-orders-view"

export const metadata: Metadata = { title: "Shopify orders" }

export default function Page() {
  return <ShopifyOrdersView />
}
