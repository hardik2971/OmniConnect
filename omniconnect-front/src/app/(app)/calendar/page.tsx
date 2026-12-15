import { Suspense } from "react"
import type { Metadata } from "next"
import { CalendarView } from "@/components/crm/calendar-view"

export const metadata: Metadata = { title: "Calendar" }

export default function Page() {
  return (
    <Suspense>
      <CalendarView />
    </Suspense>
  )
}
