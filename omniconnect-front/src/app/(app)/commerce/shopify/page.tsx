import { Suspense } from "react"
import type { Metadata } from "next"
import { ShopifyStoreView } from "@/components/commerce/shopify-store-view"

export const metadata: Metadata = { title: "Shopify store" }

export default function Page() {
  return (
    <Suspense>
      <ShopifyStoreView />
    </Suspense>
  )
}
