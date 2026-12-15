import { Suspense } from "react"
import type { Metadata } from "next"
import { ReferenceView } from "@/components/connectors/reference-view"

export const metadata: Metadata = { title: "API reference" }

export default function Page() {
  return (
    <Suspense>
      <ReferenceView />
    </Suspense>
  )
}
