import { Suspense } from "react"
import type { Metadata } from "next"
import { DeskTicketDetailsView } from "@/components/support-desk/desk-ticket-details-view"

export const metadata: Metadata = { title: "Answer a ticket" }

export default function Page() {
  return (
    <Suspense>
      <DeskTicketDetailsView />
    </Suspense>
  )
}
