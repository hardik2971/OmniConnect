import type { Metadata } from "next"
import { ContactSourcesView } from "@/components/settings/simple-resources"

export const metadata: Metadata = { title: "Contact sources" }

export default function Page() {
  return <ContactSourcesView />
}
