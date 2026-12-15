import { Suspense } from "react"
import type { Metadata } from "next"
import { PipelinesView } from "@/components/crm/pipelines-view"

export const metadata: Metadata = { title: "Pipelines" }

export default function Page() {
  return (
    <Suspense>
      <PipelinesView />
    </Suspense>
  )
}
