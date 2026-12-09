import type { Metadata } from "next"
import { BlockedNumbersView } from "@/components/contacts/blocked-view"

export const metadata: Metadata = { title: "Blocked contacts" }

export default function Page() {
  return <BlockedNumbersView inSettings />
}
