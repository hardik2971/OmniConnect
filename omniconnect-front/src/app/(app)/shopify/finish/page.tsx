import { Suspense } from "react"
import type { Metadata } from "next"
import { ShopifyFinishView } from "@/components/commerce/shopify-finish-view"

export const metadata: Metadata = { title: "Connecting Shopify" }

export default function Page() {
  return (
    <Suspense>
      <ShopifyFinishView />
    </Suspense>
  )
}
