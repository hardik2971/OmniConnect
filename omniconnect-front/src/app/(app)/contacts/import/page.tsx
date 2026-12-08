import type { Metadata } from "next"
import { ImportView } from "@/components/contacts/import-view"

export const metadata: Metadata = { title: "Import contacts" }

export default function Page() {
  return <ImportView />
}
