import { Suspense } from "react"
import type { Metadata } from "next"
import { SignInView } from "@/components/auth/signin-view"

export const metadata: Metadata = { title: "Sign in" }

export default function Page() {
  return (
    <Suspense>
      <SignInView />
    </Suspense>
  )
}
