import { Suspense } from "react"
import type { Metadata } from "next"
import { TicketDetailsView } from "@/components/help/ticket-details-view"

export const metadata: Metadata = { title: "Support ticket" }

export default function Page() {
  return (
    <Suspense>
      <TicketDetailsView />
    </Suspense>
  )
}
