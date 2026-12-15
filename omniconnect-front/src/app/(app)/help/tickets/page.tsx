import { Suspense } from "react"
import type { Metadata } from "next"
import { TicketsView } from "@/components/help/tickets-view"

export const metadata: Metadata = { title: "Support tickets" }

export default function Page() {
  return (
    <Suspense>
      <TicketsView />
    </Suspense>
  )
}
