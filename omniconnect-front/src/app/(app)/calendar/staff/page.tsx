import { Suspense } from "react"
import type { Metadata } from "next"
import { StaffView } from "@/components/crm/staff-view"

export const metadata: Metadata = { title: "Staff" }

export default function Page() {
  return (
    <Suspense>
      <StaffView />
    </Suspense>
  )
}
