import { Suspense } from "react"
import type { Metadata } from "next"
import { DocsView } from "@/components/help/docs-view"

export const metadata: Metadata = { title: "Guides" }

export default function Page() {
  return (
    <Suspense>
      <DocsView />
    </Suspense>
  )
}
