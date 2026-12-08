import type { Metadata } from "next"
import { CheckoutView } from "@/components/commerce/checkout-view"

export const metadata: Metadata = { title: "Checkout" }

export default function Page() {
  return <CheckoutView />
}
