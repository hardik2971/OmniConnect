import { Suspense } from "react"
import type { Metadata } from "next"
import { VerifyView } from "@/components/auth/verify-view"

export const metadata: Metadata = { title: "Two-step verification" }

export default function Page() {
  return (
    <Suspense>
      <VerifyView />
    </Suspense>
  )
}
