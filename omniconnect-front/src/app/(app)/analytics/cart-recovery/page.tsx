import type { Metadata } from "next"
import { CartRecoveryView } from "@/components/analytics/cart-recovery-view"

export const metadata: Metadata = { title: "Cart recovery" }

export default function Page() {
  return <CartRecoveryView />
}
