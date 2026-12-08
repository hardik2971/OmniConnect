import type { Metadata } from "next"
import { AttributesView } from "@/components/contacts/attributes-view"

export const metadata: Metadata = { title: "Contact attributes" }

export default function Page() {
  return <AttributesView />
}
