import type { Metadata } from "next"
import { ChargesView } from "@/components/billing/charges-view"

export const metadata: Metadata = { title: "Charges" }

export default function Page() {
  return <ChargesView />
}
