import { Suspense } from "react"
import type { Metadata } from "next"
import { DeskTicketsView } from "@/components/support-desk/desk-tickets-view"

export const metadata: Metadata = { title: "Support desk" }

export default function Page() {
  return (
    <Suspense>
      <DeskTicketsView />
    </Suspense>
  )
}
