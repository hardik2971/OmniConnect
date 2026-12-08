import { Suspense } from "react"
import type { Metadata } from "next"
import { AcceptInviteView } from "@/components/auth/accept-invite-view"

export const metadata: Metadata = { title: "Accept invitation" }

export default function Page() {
  return (
    <Suspense>
      <AcceptInviteView />
    </Suspense>
  )
}
