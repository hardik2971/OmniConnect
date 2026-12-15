import { Suspense } from "react"
import type { Metadata } from "next"
import { FlowAnswersView } from "@/components/automations/flow-answers-view"

export const metadata: Metadata = { title: "Form answers" }

export default function Page() {
  return (
    <Suspense>
      <FlowAnswersView />
    </Suspense>
  )
}
