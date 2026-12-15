import { Suspense } from "react"
import type { Metadata } from "next"
import { BookingLinksView } from "@/components/crm/booking-links-view"

export const metadata: Metadata = { title: "Booking links" }

export default function Page() {
  return (
    <Suspense>
      <BookingLinksView />
    </Suspense>
  )
}
