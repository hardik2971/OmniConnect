import { Suspense } from "react"
import type { Metadata } from "next"
import { SignUpView } from "@/components/auth/signup-view"

export const metadata: Metadata = { title: "Create your workspace" }

export default function Page() {
  return (
    <Suspense>
      <SignUpView />
    </Suspense>
  )
}
