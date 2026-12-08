import { Suspense } from "react"
import type { Metadata } from "next"
import { AccountsView } from "@/components/auth/accounts-view"

export const metadata: Metadata = { title: "Choose a workspace" }

export default function Page() {
  return (
    <Suspense>
      <AccountsView />
    </Suspense>
  )
}
