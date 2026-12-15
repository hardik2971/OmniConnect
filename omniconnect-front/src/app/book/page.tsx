import { Suspense } from "react"
import type { Metadata } from "next"
import { PublicBookingView } from "@/components/crm/public-booking-view"

export const metadata: Metadata = { title: "Book an appointment", robots: { index: false, follow: false } }

/** Public: customers choose a free time here (`/book?l=<slug>`). */
export default function Page() {
  return (
    <main className="flex min-h-dvh items-start justify-center bg-surface-2/40 px-4 py-8 sm:items-center sm:py-12">
      <Suspense>
        <PublicBookingView />
      </Suspense>
    </main>
  )
}
