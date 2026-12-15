import type { Metadata } from "next"
import { LeadsView } from "@/components/contacts/leads-view"

export const metadata: Metadata = { title: "Ad leads" }

export default function Page() {
  return <LeadsView />
}
