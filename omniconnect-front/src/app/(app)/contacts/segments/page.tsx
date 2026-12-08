import type { Metadata } from "next"
import { SegmentsView } from "@/components/contacts/segments-view"

export const metadata: Metadata = { title: "Segments" }

export default function Page() {
  return <SegmentsView />
}
