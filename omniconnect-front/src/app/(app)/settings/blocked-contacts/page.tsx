import type { Metadata } from "next"
import { BlockedContactsView } from "@/components/settings/simple-resources"

export const metadata: Metadata = { title: "Blocked contacts" }

export default function Page() {
  return <BlockedContactsView />
}
