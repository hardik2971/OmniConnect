import type { Metadata } from "next"
import { StorefrontView } from "@/components/commerce/storefront-view"

export const metadata: Metadata = { title: "Storefront" }

export default function Page() {
  return <StorefrontView />
}
