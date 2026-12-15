import type { Metadata } from "next"
import { WooCommerceView } from "@/components/commerce/woocommerce-view"

export const metadata: Metadata = { title: "WooCommerce" }

export default function Page() {
  return <WooCommerceView />
}
