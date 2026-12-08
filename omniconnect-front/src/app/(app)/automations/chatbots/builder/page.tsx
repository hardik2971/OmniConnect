import { Suspense } from "react"
import type { Metadata } from "next"
import { BuilderView } from "@/components/bot-builder/builder-view"

export const metadata: Metadata = { title: "Chatbot builder" }

export default function Page() {
  return (
    <Suspense>
      <BuilderView />
    </Suspense>
  )
}
