import { Suspense } from "react"
import type { Metadata } from "next"
import { InboxView } from "@/components/inbox/inbox-view"

export const metadata: Metadata = { title: "Team inbox" }

export default function Page() {
  return (
    <Suspense>
      <InboxView />
    </Suspense>
  )
}
